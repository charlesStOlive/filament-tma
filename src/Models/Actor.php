<?php

namespace CharlesStOlive\FilamentTma\Models;

use CharlesStOlive\FilamentTma\Support\HostedClients;
use CharlesStOlive\FilamentTma\Support\Terms;
use CharlesStOlive\FilamentTma\Support\Tma;
use CharlesStOlive\FilamentTma\Support\Viewpoint;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Une personne qui agit sur un ticket : un utilisateur d'ici (`user_id`) ou d'une autre application (son id là-bas,
 * `remote_id`, dans l'installation `instance_uid`). Le nom et l'e-mail sont une copie, rafraîchie à chaque
 * écriture : l'historique reste lisible même si l'utilisateur disparaît.
 *
 * @property string $instance_uid
 * @property string $remote_id
 * @property int|null $user_id
 * @property string $name
 * @property string|null $email
 */
class Actor extends Model
{
    protected $table = 'tma_actors';

    protected $guarded = [];

    /**
     * Les acteurs qu'est une personne : elle-même ici ; un membre du Support, dans une application cliente, aussi
     * lui-même dans le maître (`Agent`).
     *
     * @return array<int, int>
     */
    public static function idsFor(?Authenticatable $user): array
    {
        if ($user === null) {
            return [];
        }

        $agent = Agent::for($user);

        return static::query()
            ->where(fn (Builder $q): Builder => $q->where('instance_uid', Viewpoint::instanceUid($user))->where('user_id', $user->getAuthIdentifier()))
            ->when($agent, fn (Builder $q): Builder => $q->orWhere(fn (Builder $q): Builder => $q
                ->where('instance_uid', $agent->master_uid)
                ->where('remote_id', (string) $agent->master_user_id)))
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * Les acteurs dont une personne voit les affaires dans ses listes : elle-même ; tout un client hébergé, pour qui
     * regarde son panel sans y avoir de compte. Ne dit pas qui elle est : une note privée suit `idsFor()`.
     *
     * @return array<int, int>
     */
    public static function idsSeenBy(?Authenticatable $user): array
    {
        return $user === null || Viewpoint::mayWrite($user) ? self::idsFor($user)
            : static::query()->where('instance_uid', Viewpoint::instanceUid($user))->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
    }

    /** L'acteur d'un utilisateur de cette application (créé au besoin, nom et e-mail mis à jour). */
    public static function forUser(Authenticatable $user): self
    {
        $name = (string) ($user->name ?? $user->email ?? $user->getAuthIdentifier());

        // Qui regarde le panel d'un client n'est pas l'une de ses personnes : rien ne s'enregistre.
        if (! Viewpoint::mayWrite($user)) {
            return new self([
                'instance_uid' => Viewpoint::instanceUid($user), 'remote_id' => (string) $user->getAuthIdentifier(),
                'name' => $name, 'email' => $user->email ?? null,
            ]);
        }

        return self::fromInstance(Viewpoint::instanceUid($user), (string) $user->getAuthIdentifier(), $name, $user->email ?? null, $user->getAuthIdentifier());
    }

    /** L'acteur d'un utilisateur d'une installation donnée, tel qu'elle le décrit. */
    public static function fromInstance(string $instanceUid, string $remoteId, string $name, ?string $email = null, int|string|null $userId = null): self
    {
        // Une personne d'un client hébergé a son compte ici.
        $userId ??= HostedClients::hasUser($instanceUid, $remoteId) ? (int) $remoteId : null;

        $actor = self::firstOrNew(['instance_uid' => $instanceUid, 'remote_id' => $remoteId]);
        $actor->fill(['name' => $name, 'email' => $email, 'user_id' => $userId ?? $actor->user_id]);

        if ($actor->isDirty()) {
            $actor->save();
        }

        return $actor;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(Tma::userModel(), 'user_id');
    }

    /**
     * Son compte dans cette application, s'il en a un où la prévenir : une personne d'ici, ou d'un client hébergé tant
     * que son compte est ouvert.
     */
    public function userHere(): ?Authenticatable
    {
        $user = $this->user;

        return $user !== null && ($this->isLocal() || HostedClients::uidFor($user) === $this->instance_uid) ? $user : null;
    }

    public function isLocal(): bool
    {
        return Tma::isHere($this->instance_uid);
    }

    /**
     * D'où vient une personne qui n'est pas d'ici, pour la chronologie : le Support, vu d'une application cliente ;
     * le nom court de son client (« EDM »), vu du Support. Null pour une personne d'ici.
     */
    public function team(): ?string
    {
        if ($this->instance_uid === Viewpoint::instanceUid()) {
            return null;
        }

        return Viewpoint::isClient() ? Terms::support() : Terms::clientOrInstance($this->instance_uid);
    }

    public function isUser(?Authenticatable $user): bool
    {
        return $user !== null && $this->instance_uid === Viewpoint::instanceUid($user) && (string) $this->user_id === (string) $user->getAuthIdentifier();
    }
}
