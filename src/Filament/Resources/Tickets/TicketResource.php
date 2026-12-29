<?php

namespace CharlesStOlive\FilamentTma\Filament\Resources\Tickets;

use CharlesStOlive\FilamentStateFusionEnhanced\Tables\Filters\StateFusionSelectFilter;
use CharlesStOlive\FilamentTma\Enums\Priority;
use CharlesStOlive\FilamentTma\Enums\Side;
use CharlesStOlive\FilamentTma\Enums\SyncStatus;
use CharlesStOlive\FilamentTma\Enums\TicketOpening;
use CharlesStOlive\FilamentTma\Filament\Resources\Tickets\Pages\CreateTicket;
use CharlesStOlive\FilamentTma\Filament\Resources\Tickets\Pages\EditTicket;
use CharlesStOlive\FilamentTma\Filament\Resources\Tickets\Pages\ListTickets;
use CharlesStOlive\FilamentTma\Filament\Resources\Tickets\Pages\ViewTicket;
use CharlesStOlive\FilamentTma\Filament\Resources\Tickets\RelationManagers\TimeEntriesRelationManager;
use CharlesStOlive\FilamentTma\Filament\Resources\Tickets\Schemas\TicketForm;
use CharlesStOlive\FilamentTma\Filament\Resources\Tickets\Schemas\TicketInfolist;
use CharlesStOlive\FilamentTma\Models\Actor;
use CharlesStOlive\FilamentTma\Models\Agent;
use CharlesStOlive\FilamentTma\Models\Instance;
use CharlesStOlive\FilamentTma\Models\Ticket;
use CharlesStOlive\FilamentTma\States\Ticket\Draft;
use CharlesStOlive\FilamentTma\States\Ticket\TicketState;
use CharlesStOlive\FilamentTma\Support\ClientLinks;
use CharlesStOlive\FilamentTma\Support\Clipboard;
use CharlesStOlive\FilamentTma\Support\Duration;
use CharlesStOlive\FilamentTma\Support\Help;
use CharlesStOlive\FilamentTma\Support\Orthography;
use CharlesStOlive\FilamentTma\Support\Terms;
use CharlesStOlive\FilamentTma\Support\Tma;
use CharlesStOlive\FilamentTma\Support\TmaGate;
use CharlesStOlive\FilamentTma\Support\Viewpoint;
use CharlesStOlive\FilamentTma\Workflow\Context;
use CharlesStOlive\FilamentTma\Workflow\TicketWorkflow;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Guava\FilamentKnowledgeBase\Contracts\HasKnowledgeBase;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use UnitEnum;

/**
 * Les tickets de TMA.
 *
 * Droits, au format de charlesstolive/filament-permission-manager (`permissions:sync` les crée), sans en dépendre :
 * - la liste : `tma.ticket.viewany`, `view`, `create`, `edit`, `delete` (policy de repli du gestionnaire) ;
 * - qui est qui : `correspond` (correspondant du Support, dans une application cliente : faire une demande, la
 *   transmettre, en être le demandeur) et `handle` (membre du Support, dans le maître : traiter les demandes) ;
 * - à côté du workflow : `note`, `time`, `sync`, `remind`, `notify` ; les forçages `force-close` et `force-return` ;
 * - avec filament-prism installé : `ai.orthography`, corriger l'orthographe avec l'IA (voir `Support\Orthography`).
 *
 * Les passages normaux ne sont pas des droits : ils suivent le tour (`Workflow\TicketWorkflow`, addendum §3). De même,
 * on ne modifie la demande qu'en en étant l'auteur, tant qu'aucun message ne l'a suivie, et le Support ne retouche le
 * titre et la priorité qu'à son tour.
 */
class TicketResource extends Resource implements HasKnowledgeBase
{
    protected static ?string $model = Ticket::class;

    protected static ?string $slug = 'tma/tickets';

    protected static ?string $recordTitleAttribute = 'title';

    /** La colonne calculée de la liste : le temps passé sur le ticket, en minutes (`withTimeSpent()`). */
    public const TIME_SPENT = 'time_spent_minutes';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-lifebuoy';

    /** Lu par filament-permission-manager : les permissions restent `tma.ticket.*`, où que la liste soit rangée. */
    protected static ?string $permissionPrefix = 'tma.ticket';

    /** @var array<int, string> */
    protected static array $specificPermissions = [
        TmaGate::CORRESPOND, TmaGate::HANDLE, TmaGate::NOTE, TmaGate::TIME, TmaGate::SYNC, TmaGate::REMIND, TmaGate::NOTIFY,
        TmaGate::FORCE_CLOSE, TmaGate::FORCE_RETURN,
    ];

    /** @var array<string, string> Des clés de traduction : filament-permission-manager les traduit à l'affichage. */
    protected static array $permissionLabels = [
        TmaGate::CORRESPOND => 'filament-tma::permissions.ticket.correspond',
        TmaGate::HANDLE => 'filament-tma::permissions.ticket.handle',
        TmaGate::FORCE_CLOSE => 'filament-tma::permissions.ticket.force_close',
        TmaGate::FORCE_RETURN => 'filament-tma::permissions.ticket.force_return',
        TmaGate::NOTE => 'filament-tma::permissions.note',
        TmaGate::TIME => 'filament-tma::permissions.time',
        TmaGate::SYNC => 'filament-tma::permissions.sync',
        TmaGate::REMIND => 'filament-tma::permissions.ticket.remind',
        TmaGate::NOTIFY => 'filament-tma::permissions.ticket.notify',
    ];

    /** @var array<string, string> */
    protected static array $permissionFamilies = [Orthography::FAMILY => Orthography::FAMILY_LABEL];

    /** @return array<string, string> */
    public static function permissionActions(): array
    {
        return Orthography::permissionActions();
    }

    public static function getModelLabel(): string
    {
        return __('filament-tma::tickets.model.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('filament-tma::tickets.model.plural');
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return config('filament-tma.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        return config('filament-tma.navigation.sort');
    }

    public static function canCreate(): bool
    {
        return auth()->user() !== null && app(TicketWorkflow::class)->mayCreate(Context::current()) && parent::canCreate();
    }

    /** Son auteur, tant qu'aucun message n'a suivi la demande ; le Support, à son tour (titre et priorité). */
    public static function canEdit(Model $record): bool
    {
        /** @var Ticket $record */
        if (auth()->user() === null) {
            return false;
        }

        $workflow = app(TicketWorkflow::class);

        return ($workflow->mayEditDemand($record, Context::current()) || $workflow->mayQualify($record, Context::current()))
            && parent::canEdit($record);
    }

    /** Un brouillon, par son auteur. */
    public static function canDelete(Model $record): bool
    {
        /** @var Ticket $record */
        return $record->state instanceof Draft
            && auth()->user() !== null
            && app(TicketWorkflow::class)->mayEditDemand($record, Context::current())
            && parent::canDelete($record);
    }

    /** Le menu d'aide de la page : les tickets, leur chronologie, et ce qu'il faut comprendre du module. */
    public static function getDocumentation(): array|string
    {
        return Help::menu(['tma.tickets', 'tma.comprendre.la-main', 'tma.chronologie', 'tma.tickets.cloture-automatique', 'tma.comprendre']);
    }

    public static function form(Schema $schema): Schema
    {
        return TicketForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return TicketInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => static::withTimeSpent($query))
            ->defaultSort('last_activity_at', 'desc')
            ->columns([
                TextColumn::make('number')->label(__('filament-tma::common.number'))->searchable()->sortable(),
                TextColumn::make('sourceInstance.name')->label(__('filament-tma::common.application'))
                    ->visible(fn (): bool => Viewpoint::isSupport())->toggleable(),
                TextColumn::make('title')->label(__('filament-tma::common.title'))->searchable()->limit(60)->wrap(),
                TextColumn::make('state')->label(__('filament-tma::common.state'))->badge(),
                TextColumn::make('waiting_on')->label(__('filament-tma::common.waiting_for'))->badge()->placeholder('—')
                    ->state(fn (Ticket $record): ?string => $record->waitingOnFor(auth()->user()))
                    ->color(fn (Ticket $record): string => match (true) {
                        $record->waitingOnFor(auth()->user()) === __('filament-tma::common.you') => 'warning',
                        $record->sideInCharge() === Side::Handler => 'info',
                        default => 'gray',
                    }),
                TextColumn::make('priority')->label(__('filament-tma::common.priority'))->badge()->sortable(),
                // Quand le Support écrit au client, sa personne n'est pas demandeur : on le dit dessous.
                TextColumn::make('requester.name')->label(__('filament-tma::common.requester'))->toggleable()
                    ->description(fn (Ticket $record): ?string => match (true) {
                        $record->opening->fromSupport() => __('filament-tma::tickets.addressed_by_support'),
                        $record->opening === TicketOpening::OnBehalf => __('filament-tma::tickets.on_their_behalf'),
                        default => null,
                    }),
                TextColumn::make('assignee.name')->label(__('filament-tma::common.support_contact'))->placeholder('—')->toggleable(),
                TextColumn::make('sync_status')->label(__('filament-tma::common.sync'))->badge()
                    ->visible(fn (): bool => Viewpoint::isSupport() || Tma::serviceDeskAvailable())
                    ->toggleable(isToggledHiddenByDefault: true),
                // Le temps d'un ticket en unité automatique, la somme des tickets filtrés dans l'unité des sommes
                // (`time.display_unit`), comme partout ailleurs.
                TextColumn::make(self::TIME_SPENT)->label(__('filament-tma::common.time_spent'))
                    ->state(fn (Ticket $record): ?int => ((int) $record->getAttribute(self::TIME_SPENT)) ?: null)
                    ->formatStateUsing(fn (int $state): string => Duration::format($state, Duration::AUTO))
                    ->placeholder('—')
                    ->alignEnd()
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy(self::TIME_SPENT, $direction))
                    ->summarize(Sum::make('total')->label(__('filament-tma::tickets.time_totals.list'))
                        ->formatStateUsing(fn (mixed $state): string => Duration::format((int) $state)))
                    ->toggleable(),
                TextColumn::make('last_activity_at')->label(__('filament-tma::common.last_activity'))->since()->sortable(),
            ])
            ->filters([
                // Les valeurs d'office sont celles d'un raccourci de la liste (`ListTickets::shortcuts()`) : « Mes
                // demandes » dans une application cliente, « Actifs » ailleurs et pour un membre du Support.
                Filter::make('awaiting')->label(__('filament-tma::tickets.filters.waiting_for_me'))->toggle()
                    ->query(fn (Builder $query): Builder => $query->awaiting(auth()->user())),
                Filter::make('mine')->label(__('filament-tma::tickets.filters.my_requests'))->toggle()
                    ->default(fn (): bool => static::showsOwnRequestsFirst())
                    ->query(fn (Builder $query): Builder => $query->whereIn('requester_actor_id', Actor::query()
                        ->where('instance_uid', Viewpoint::instanceUid())
                        ->where('user_id', auth()->id())
                        ->select('id'))),
                StateFusionSelectFilter::make('state')->label(__('filament-tma::common.state'))->multiple()
                    ->default(TicketState::active()),
                SelectFilter::make('priority')->label(__('filament-tma::common.priority'))->options(Priority::class)->multiple(),
                SelectFilter::make('source_instance_uid')->label(__('filament-tma::common.application'))
                    ->visible(fn (): bool => Viewpoint::isSupport())
                    ->options(fn (): array => Instance::query()->orderBy('name')->pluck('name', 'uid')->all()),
                SelectFilter::make('sync_status')->label(__('filament-tma::common.sync'))->options(SyncStatus::class)
                    ->visible(fn (): bool => Viewpoint::isSupport() || Tma::serviceDeskAvailable()),
            ])
            ->recordActions([
                ViewAction::make(),
                static::copyClientLinkAction()->iconButton(),
            ]);
    }

    /**
     * Le temps passé sur chaque ticket, en minutes, dans la colonne `TIME_SPENT` de la liste (pour l'afficher, la trier
     * et en faire la somme) : dans le maître, la somme de ses saisies ; chez le client, le total reçu
     * (`time_total_minutes`, `Sync\TimeTotals`).
     */
    public static function withTimeSpent(Builder $query): Builder
    {
        if (Tma::isMaster()) {
            return $query->withSum('timeEntries as '.self::TIME_SPENT, 'minutes');
        }

        if ($query->getQuery()->columns === null) {
            $query->select($query->qualifyColumn('*'));
        }

        return $query->addSelect($query->qualifyColumn('time_total_minutes').' as '.self::TIME_SPENT);
    }

    /**
     * Dans une application cliente, chacun voit d'abord ses propres demandes. Pas un membre du Support : il n'y
     * demande rien, il traite celles de tous. Ni qui regarde le panel d'un client.
     */
    public static function showsOwnRequestsFirst(): bool
    {
        return Viewpoint::isClient() && Viewpoint::mayWrite() && Agent::for(auth()->user()) === null;
    }

    /**
     * Maître : « Copier le lien chez EDM » — l'adresse de la fiche du ticket dans son application cliente, à donner au
     * client (`Support\ClientLinks`). Pour un ticket qu'elle a reçu (pas un brouillon).
     */
    public static function copyClientLinkAction(): Action
    {
        return Action::make('copyClientLink')
            ->label(fn (Ticket $record): string => __('filament-tma::tickets.client_link.copy', ['client' => Terms::clientOrInstance($record->source_instance_uid)]))
            ->tooltip(fn (Ticket $record): string => __('filament-tma::tickets.client_link.copy', ['client' => Terms::clientOrInstance($record->source_instance_uid)]))
            ->icon('heroicon-m-link')
            ->color('gray')
            ->visible(fn (Ticket $record): bool => ClientLinks::ticket($record) !== null)
            ->alpineClickHandler(fn (Ticket $record): string => Clipboard::js(
                (string) ClientLinks::ticket($record),
                __('filament-tma::tickets.client_link.copied', ['client' => Terms::clientOrInstance($record->source_instance_uid)]),
            ));
    }

    /**
     * La fiche s'ouvre par l'id d'ici (les liens de l'application) ou par l'ulid, l'identité commune à toutes les
     * applications : le lien que le Support copie pour le client (`Support\ClientLinks`), qui n'y connaît pas l'id.
     */
    public static function resolveRecordRouteBinding(int|string $key, ?Closure $modifyQuery = null): ?Model
    {
        if (! is_string($key) || ! Str::isUlid($key)) {
            return parent::resolveRecordRouteBinding($key, $modifyQuery);
        }

        $query = static::getRecordRouteBindingEloquentQuery();

        if ($modifyQuery !== null) {
            $query = $modifyQuery($query) ?? $query;
        }

        return $query->where($query->qualifyColumn('ulid'), strtolower($key))->first();
    }

    public static function getRelations(): array
    {
        return [
            TimeEntriesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTickets::route('/'),
            'create' => CreateTicket::route('/create'),
            'view' => ViewTicket::route('/{record}'),
            'edit' => EditTicket::route('/{record}/edit'),
        ];
    }
}
