<?php

namespace CharlesStOlive\FilamentTma\Filament\Resources\Projects\RelationManagers;

use CharlesStOlive\FilamentTma\Filament\Resources\Projects\ProjectResource;
use CharlesStOlive\FilamentTma\Filament\Resources\Projects\Tables\TicketCandidatesTable;
use CharlesStOlive\FilamentTma\Filament\Resources\Tickets\TicketResource;
use CharlesStOlive\FilamentTma\Models\Project;
use CharlesStOlive\FilamentTma\Models\Ticket;
use CharlesStOlive\FilamentTma\Support\Duration;
use CharlesStOlive\FilamentTma\Support\Help;
use CharlesStOlive\FilamentTma\Support\Tma;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\TableSelect;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Les tickets de TMA d'un projet, à côté de ses tâches (un onglet chacun) : créés dans le projet ou depuis l'une de ses
 * tâches, ou associés ensuite par le Support. Ils restent des tickets de la TMA : leur temps compte dans la TMA (le
 * forfait), pas dans celui du projet ; la liste en donne le total.
 *
 * Le Support (le maître, avec le droit de modifier les projets) en associe d'autres de la même application ou en
 * retire ; « Nouveau ticket » en crée un dans le projet, des deux côtés, pour qui peut créer des tickets.
 */
class TicketsRelationManager extends RelationManager
{
    protected static string $relationship = 'tickets';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('filament-tma::projects.tickets.heading');
    }

    /** Les actions d'ici sont les nôtres (`mayArrange()`), pas celles de Filament. */
    public function isReadOnly(): bool
    {
        return true;
    }

    /** Ranger des tickets dans le projet ou les en sortir : le Support, avec le droit de modifier le projet. */
    protected function mayArrange(): bool
    {
        return Tma::isMaster() && ProjectResource::canEdit($this->getOwnerRecord());
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => TicketResource::withTimeSpent($query)->with('requester'))
            ->defaultSort('last_activity_at', 'desc')
            ->description(__('filament-tma::projects.tickets.description'))
            ->recordUrl(fn (Ticket $record): ?string => TicketResource::canView($record) ? TicketResource::getUrl('view', ['record' => $record]) : null)
            ->columns([
                TextColumn::make('number')->label(__('filament-tma::common.number'))->searchable()->sortable(),
                TextColumn::make('title')->label(__('filament-tma::common.title'))->searchable()->limit(60)->wrap(),
                TextColumn::make('state')->label(__('filament-tma::common.state'))->badge(),
                TextColumn::make('requester.name')->label(__('filament-tma::common.requester'))->placeholder('—')->toggleable(),
                // Le temps d'un ticket en unité automatique, leur somme dans l'unité des sommes, comme dans la liste des tickets.
                TextColumn::make(TicketResource::TIME_SPENT)->label(__('filament-tma::common.time_spent'))
                    ->state(fn (Ticket $record): ?int => ((int) $record->getAttribute(TicketResource::TIME_SPENT)) ?: null)
                    ->formatStateUsing(fn (int $state): string => Duration::format($state, Duration::AUTO))
                    ->placeholder('—')
                    ->alignEnd()
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy(TicketResource::TIME_SPENT, $direction))
                    ->summarize(Sum::make('total')->label(__('filament-tma::projects.tickets.total'))
                        ->formatStateUsing(fn (mixed $state): string => Duration::format((int) $state))),
                TextColumn::make('last_activity_at')->label(__('filament-tma::common.last_activity'))->since()->sortable(),
            ])
            ->headerActions([
                $this->associateAction(),
                Action::make('newTicket')
                    ->label(__('filament-tma::projects.tickets.create'))
                    ->icon('heroicon-m-plus')
                    ->url(fn (): string => TicketResource::getUrl('create', ['project' => $this->getOwnerRecord()->getKey()]))
                    ->visible(fn (): bool => TicketResource::canCreate()),
            ])
            ->recordActions([
                Action::make('removeFromProject')
                    ->label(__('filament-tma::projects.tickets.remove'))
                    ->tooltip(__('filament-tma::projects.tickets.remove'))
                    ->icon('heroicon-m-link-slash')
                    ->iconButton()
                    ->color('gray')
                    ->requiresConfirmation()
                    ->modalHeading(fn (Ticket $record): string => __('filament-tma::projects.tickets.remove_heading', ['ticket' => $record->number]))
                    ->modalDescription(__('filament-tma::projects.tickets.remove_description'))
                    ->visible(fn (): bool => $this->mayArrange())
                    ->action(function (Ticket $record): void {
                        $record->putInProject(null);
                        Notification::make()->success()->title(trans_choice('filament-tma::projects.tickets.removed', 1, ['n' => 1]))->send();
                    }),
            ])
            ->toolbarActions([
                BulkAction::make('removeFromProject')
                    ->label(__('filament-tma::projects.tickets.remove'))
                    ->icon('heroicon-m-link-slash')
                    ->color('gray')
                    ->requiresConfirmation()
                    ->modalDescription(__('filament-tma::projects.tickets.remove_description'))
                    ->visible(fn (): bool => $this->mayArrange())
                    ->deselectRecordsAfterCompletion()
                    ->action(function (Collection $records): void {
                        $records->each(fn (Ticket $ticket) => $ticket->putInProject(null));
                        Notification::make()->success()->title(trans_choice('filament-tma::projects.tickets.removed', $records->count(), ['n' => $records->count()]))->send();
                    }),
            ])
            ->emptyStateIcon('heroicon-o-lifebuoy')
            ->emptyStateHeading(__('filament-tma::projects.tickets.empty'))
            ->emptyStateDescription(fn (): ?string => $this->mayArrange() ? __('filament-tma::projects.tickets.empty_help') : null);
    }

    /**
     * « Associer des tickets » : une fenêtre et, dedans, une table Filament (`TableSelect`, `TicketCandidatesTable`)
     * des tickets de l'application du projet qui n'y sont pas encore : recherche, filtres, colonnes, cases à cocher.
     * Un ticket coché dans un autre projet en change. Plus rien à associer : pas de bouton « Associer ».
     */
    protected function associateAction(): Action
    {
        return Action::make('associateTickets')
            ->label(__('filament-tma::projects.tickets.associate'))
            ->icon('heroicon-m-link')
            ->color('gray')
            ->modalHeading(__('filament-tma::projects.tickets.associate'))
            ->modalDescription(__('filament-tma::projects.tickets.associate_description'))
            ->modalWidth(Width::SixExtraLarge)
            ->modalSubmitActionLabel(__('filament-tma::projects.tickets.associate_submit'))
            ->modalSubmitAction(fn (Action $action): Action|false => $this->candidates()->exists() ? $action : false)
            ->visible(fn (): bool => $this->mayArrange())
            ->schema([
                TableSelect::make('tickets')->hiddenLabel()
                    ->multiple()
                    ->tableConfiguration(TicketCandidatesTable::class)
                    ->tableArguments(fn (): array => ['project' => $this->getOwnerRecord()->getKey()])
                    ->required()
                    ->validationMessages(['required' => __('filament-tma::projects.tickets.none_checked')])
                    ->hintAction(Help::action('tma.projets', __('filament-tma::common.projects_help'))),
            ])
            ->action(function (array $data): void {
                // La table ne fait que montrer : seuls les tickets à associer le sont, quoi que le navigateur envoie.
                $tickets = $this->candidates()->whereKey(array_map('intval', (array) $data['tickets']))->get();
                $tickets->each(fn (Ticket $ticket) => $ticket->putInProject($this->getOwnerRecord()));

                Notification::make()->success()
                    ->title(trans_choice('filament-tma::projects.tickets.associated', $tickets->count(), ['n' => $tickets->count()]))
                    ->send();
            });
    }

    /** Les tickets de l'application du projet qui n'y sont pas. */
    protected function candidates(): Builder
    {
        /** @var Project $project */
        $project = $this->getOwnerRecord();

        return TicketCandidatesTable::candidatesFor($project);
    }
}
