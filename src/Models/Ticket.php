<?php

namespace CharlesStOlive\FilamentTma\Models;

use CharlesStOlive\FilamentTma\Contracts\Trackable;
use CharlesStOlive\FilamentTma\Enums\Priority;
use CharlesStOlive\FilamentTma\Enums\Side;
use CharlesStOlive\FilamentTma\Enums\SyncStatus;
use CharlesStOlive\FilamentTma\Enums\TicketOpening;
use CharlesStOlive\FilamentTma\Events\TicketUpdated;
use CharlesStOlive\FilamentTma\Models\Concerns\BelongsToClient;
use CharlesStOlive\FilamentTma\Models\Concerns\HasAttachments;
use CharlesStOlive\FilamentTma\Models\Concerns\IsTrackable;
use CharlesStOlive\FilamentTma\Models\Scopes\ClientScope;
use CharlesStOlive\FilamentTma\States\Ticket\Draft;
use CharlesStOlive\FilamentTma\States\Ticket\TicketState;
use CharlesStOlive\FilamentTma\Support\HostedClients;
use CharlesStOlive\FilamentTma\Support\Html;
use CharlesStOlive\FilamentTma\Support\Terms;
use CharlesStOlive\FilamentTma\Support\Tma;
use CharlesStOlive\FilamentTma\Support\TmaGate;
use CharlesStOlive\FilamentTma\Support\Viewpoint;
use Filament\Forms\Components\RichEditor\FileAttachmentProviders\SpatieMediaLibraryFileAttachmentProvider;
use Filament\Forms\Components\RichEditor\Models\Concerns\InteractsWithRichContent;
use Filament\Forms\Components\RichEditor\Models\Contracts\HasRichContent;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Spatie\MediaLibrary\HasMedia;
use Spatie\ModelStates\HasStates;

/**
 * Un ticket de TMA. Il appartient à une seule application source (`source_instance_uid`) et, côté maître, à un
 * seul client (`client`). Son identité globale est `ulid`, la même dans toutes les applications qui le partagent ;
 * `number` est lisible (DES-0042) et unique dans son application source.
 *
 * Un ticket va toujours d'une application cliente au Support (addendum §2) : en brouillon, il reste dans l'application
 * où il est écrit ; ensuite, le maître fait autorité. Deux dimensions séparées (CDC §7.1) : l'état métier (`state`) et
 * l'état de synchronisation (`sync_status`).
 *
 * @property string $ulid
 * @property string $number
 * @property string $source_instance_uid
 * @property string $title
 * @property string|null $description
 * @property Priority $priority
 * @property TicketOpening $opening comment il s'est ouvert : demande du client, ou écrit par le Support
 * @property int|null $project_id le projet où il est rangé (`project()`)
 * @property bool $non_billable l'option « Non facturable » : tout le temps du ticket, quel que soit son état
 * @property TicketState $state
 * @property SyncStatus $sync_status
 */
class Ticket extends Model implements HasMedia, HasRichContent, Trackable
{
    use BelongsToClient;
    use HasAttachments;
    use HasStates;
    use HasUlids;
    use InteractsWithRichContent;
    use IsTrackable;
    use SoftDeletes;

    protected $table = 'tma_tickets';

    protected $guarded = [];

    protected $attributes = [
        'priority' => 'normal',
        'opening' => 'request',
        'non_billable' => false,
        'sync_status' => 'local',
    ];

    protected function casts(): array
    {
        return [
            'state' => TicketState::class,
            'priority' => Priority::class,
            'opening' => TicketOpening::class,
            'non_billable' => 'boolean',
            'sync_status' => SyncStatus::class,
            'publish_at' => 'datetime',
            'submitted_at' => 'datetime',
            'taken_at' => 'datetime',
            'waiting_since' => 'datetime',
            'paused_until' => 'datetime',
            'validation_requested_at' => 'datetime',
            'closed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'last_activity_at' => 'datetime',
            'auto_close_warned_at' => 'datetime',
            'synced_at' => 'datetime',
            'time_by_month' => 'array',
        ];
    }

    public function clientColumn(): ?string
    {
        return 'source_instance_uid';
    }

    /** Un client ne voit pas ce que le Support prépare pour lui, avant sa publication. */
    public function limitToClient(Builder $query, string $uid): void
    {
        $query->where($query->qualifyColumn('source_instance_uid'), $uid)
            ->where(fn (Builder $q): Builder => $q->where($q->qualifyColumn('state'), '!=', 'draft')->orWhere($q->qualifyColumn('created_on_instance_uid'), $uid));
    }

    /** Le Support ne voit pas la demande d'un client hébergé avant sa transmission. */
    public function hideFromSupport(Builder $query, array $hosted): void
    {
        $query->where(fn (Builder $q): Builder => $q->where($q->qualifyColumn('state'), '!=', 'draft')->orWhereNotIn($q->qualifyColumn('created_on_instance_uid'), $hosted));
    }

    /** L'ulid est l'identité globale ; la clé de route reste l'id local. */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    protected static function booted(): void
    {
        static::creating(function (Ticket $ticket): void {
            $ticket->source_instance_uid ??= Viewpoint::instanceUid();
            $ticket->created_on_instance_uid ??= Viewpoint::instanceUid();
            $ticket->last_activity_at ??= now();
            $ticket->number ??= static::nextNumber($ticket->created_on_instance_uid);

            // Parti d'une tâche, il entre dans son projet.
            if ($ticket->project_id === null && $ticket->task_id !== null) {
                $ticket->project_id = ProjectTask::query()->whereKey($ticket->task_id)->value('project_id');
            }
        });

        static::saving(function (Ticket $ticket): void {
            if ($ticket->isDirty('description') && filled($ticket->description)) {
                $ticket->description = Html::clean($ticket->description);
            }
        });
    }

    protected function setUpRichContent(): void
    {
        $this->registerRichContent('description')
            ->fileAttachmentProvider(SpatieMediaLibraryFileAttachmentProvider::make()->collection(self::CONTENT_COLLECTION));
    }

    /**
     * DES-0042 : le préfixe de l'installation où le ticket est créé, puis son compteur, sur les tickets créés là.
     * Un ticket que le Support prépare pour un client porte donc le numéro du Support (FIL-0003) : le Support ne
     * connaît pas les tickets que le client garde chez lui, et ne doit pas prendre un numéro qu'il a déjà. Un client
     * hébergé a son préfixe et son compteur, comme dans une application à lui.
     */
    public static function nextNumber(string $createdOnInstanceUid): string
    {
        return DB::transaction(function () use ($createdOnInstanceUid): string {
            // Sans le filtre par client : un brouillon qu'on ne voit pas compte aussi.
            $last = static::withoutGlobalScope(ClientScope::class)->withTrashed()
                ->where('created_on_instance_uid', $createdOnInstanceUid)
                ->lockForUpdate()
                ->orderByDesc('id')
                ->value('number');

            $next = $last !== null && preg_match('/(\d+)$/', $last, $m) ? ((int) $m[1]) + 1 : 1;

            return (HostedClients::ticketPrefix($createdOnInstanceUid) ?? Tma::ticketPrefix()).'-'.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
        });
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(Actor::class, 'requester_actor_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(Actor::class, 'assignee_actor_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Actor::class, 'created_by_actor_id');
    }

    /** La tâche projet dont ce ticket est parti, s'il en vient une. */
    public function task(): BelongsTo
    {
        return $this->belongsTo(ProjectTask::class, 'task_id');
    }

    /**
     * Le projet du ticket : créé dans le projet ou depuis l'une de ses tâches, ou associé ensuite par le Support. Il
     * reste un ticket de TMA : son temps compte dans la TMA, et le projet ne fait que le citer.
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    /**
     * Le Support range le ticket dans un projet de son application, ou l'en sort (`null`) ; le changement part chez le
     * client (`TicketUpdated`, `Listeners\QueuePush`).
     */
    public function putInProject(?Project $project): void
    {
        if ($project !== null && $project->target_instance_uid !== $this->source_instance_uid) {
            throw new \InvalidArgumentException("Le projet {$project->ulid} n'est pas celui de l'application du ticket {$this->number}.");
        }

        if ((string) $this->project_id === (string) $project?->getKey()) {
            return;
        }

        $this->forceFill(['project_id' => $project?->getKey()])->save();

        event(new TicketUpdated($this));
    }

    /** L'échange s'arrête avec le ticket ; les notes restent possibles. */
    public function acceptsMessages(): bool
    {
        return ! $this->state->isFinal();
    }

    /** L'application source, quand le maître la connaît (« Applications clientes »). */
    public function sourceInstance(): BelongsTo
    {
        return $this->belongsTo(Instance::class, 'source_instance_uid', 'uid');
    }

    public function client(): MorphTo
    {
        return $this->morphTo();
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNotIn('state', ['closed', 'cancelled']);
    }

    /**
     * Ce qui attend une personne : ses brouillons ; ses demandes quand c'est son tour (une réponse, une confirmation) ;
     * côté Support, celles dont elle est le contact et les demandes nouvelles sans contact. Dans une application
     * cliente, un membre du Support (`Agent`) est lui-même côté maître et prend les demandes du Support.
     */
    public function scopeAwaiting(Builder $query, Authenticatable $user): Builder
    {
        $me = Actor::idsSeenBy($user);
        $support = Tma::isMaster() ? Viewpoint::isSupport($user) && TmaGate::allows($user, TmaGate::HANDLE) : Agent::for($user) !== null;

        return $query->where(fn (Builder $q): Builder => $q
            ->where(fn (Builder $q): Builder => $q->where('state', 'draft')->whereIn('created_by_actor_id', $me))
            ->orWhere(fn (Builder $q): Builder => $q->whereIn('state', ['awaiting_requester', 'pending_validation'])->whereIn('requester_actor_id', $me))
            ->orWhere(fn (Builder $q): Builder => $q->whereIn('state', ['submitted', 'in_progress'])->whereIn('assignee_actor_id', $me))
            ->when($support, fn (Builder $q): Builder => $q->orWhere(fn (Builder $q): Builder => $q->where('state', 'submitted')->whereNull('assignee_actor_id'))));
    }

    /** La partie qui doit agir. Un brouillon est à la partie qui l'a créé. */
    public function sideInCharge(): ?Side
    {
        if ($this->state instanceof Draft) {
            return $this->created_on_instance_uid === $this->source_instance_uid ? Side::Requester : Side::Handler;
        }

        return $this->state->inHandsOf();
    }

    /** Qui doit agir, en clair : « Demandeur » ou le Support ; null pour un ticket terminé. */
    public function waitingOn(): ?string
    {
        return match ($this->sideInCharge()) {
            Side::Requester => __('filament-tma::common.requester'),
            Side::Handler => Terms::support(),
            null => null,
        };
    }

    /**
     * Qui doit agir, pour une personne donnée : « Vous » si c'est elle qu'on attend (le demandeur, ou le contact au
     * Support), le demandeur par son nom sinon, ou le Support.
     */
    public function waitingOnFor(?Authenticatable $user): ?string
    {
        return match ($this->sideInCharge()) {
            Side::Requester => $this->requester?->isUser($user) ? __('filament-tma::common.you') : ($this->requester?->name ?? $this->waitingOn()),
            Side::Handler => $this->assignee?->isUser($user) ? __('filament-tma::common.you') : $this->waitingOn(),
            null => null,
        };
    }

    /**
     * Les parties que représente une application donnée : l'application source est le demandeur, le maître est le
     * Support (`Workflow\Context::$instanceUid`).
     *
     * @return array<int, Side>
     */
    public function sidesOf(string $instanceUid, bool $isMaster): array
    {
        return array_values(array_filter([
            $instanceUid === $this->source_instance_uid ? Side::Requester : null,
            $isMaster ? Side::Handler : null,
        ]));
    }

    /**
     * L'application qui fait autorité est celle-ci : celle où le brouillon s'écrit, puis le maître. Le maître n'a de
     * brouillons que les siens et ceux des clients qu'il héberge.
     */
    public function authorityIsHere(): bool
    {
        return Tma::isMaster() ? ! $this->state instanceof Draft || Tma::isHere($this->created_on_instance_uid) || HostedClients::isHosted($this->created_on_instance_uid)
            : $this->state instanceof Draft && Tma::isHere($this->created_on_instance_uid);
    }

    protected function hasAutoCloseWarning(): bool
    {
        return true;
    }

    public function kind(): string
    {
        return 'ticket';
    }

    public function clientInstanceUid(): string
    {
        return $this->source_instance_uid;
    }

    /** Transmis, ou publié : un brouillon reste dans l'application où il s'écrit. */
    public function isShared(): bool
    {
        return ! $this->state instanceof Draft;
    }
}
