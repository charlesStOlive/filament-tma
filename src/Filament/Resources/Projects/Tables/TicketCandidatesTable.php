<?php

namespace CharlesStOlive\FilamentTma\Filament\Resources\Projects\Tables;

use CharlesStOlive\FilamentStateFusionEnhanced\Tables\Filters\StateFusionSelectFilter;
use CharlesStOlive\FilamentTma\Enums\Priority;
use CharlesStOlive\FilamentTma\Filament\Resources\Projects\ProjectResource;
use CharlesStOlive\FilamentTma\Filament\Resources\Tickets\TicketResource;
use CharlesStOlive\FilamentTma\Models\Actor;
use CharlesStOlive\FilamentTma\Models\Project;
use CharlesStOlive\FilamentTma\Models\Ticket;
use CharlesStOlive\FilamentTma\Support\Duration;
use CharlesStOlive\FilamentTma\Support\Tma;
use CharlesStOlive\FilamentTma\Support\Viewpoint;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * La table de « Associer des tickets » (`TicketsRelationManager`), dans la fenêtre de l'action par un `TableSelect` de
 * Filament : les tickets de l'application d'un projet qui n'y sont pas encore, à cocher, avec la recherche, les filtres
 * et les colonnes à afficher d'une table Filament.
 *
 * Son argument `project` est la clef du projet. Elle ne montre rien à qui ne peut pas y ranger de tickets (le Support,
 * avec le droit de modifier le projet) ; l'action, elle, n'associe que des tickets de `candidatesFor()`.
 */
class TicketCandidatesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => ($project = self::project($table)) !== null
                ? TicketResource::withTimeSpent(self::candidatesFor($project))->with(['requester', 'assignee', 'project'])
                : Ticket::query()->whereKey([]))
            ->defaultSort('last_activity_at', 'desc')
            ->paginated([10, 25, 50, 100])
            ->columns([
                TextColumn::make('number')->label(__('filament-tma::common.number'))->searchable()->sortable(),
                TextColumn::make('title')->label(__('filament-tma::common.title'))->searchable()->limit(60)->wrap(),
                TextColumn::make('state')->label(__('filament-tma::common.state'))->badge(),
                TextColumn::make('priority')->label(__('filament-tma::common.priority'))->badge()->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('requester.name')->label(__('filament-tma::common.requester'))->placeholder('—')->toggleable(),
                TextColumn::make('assignee.name')->label(__('filament-tma::common.support_contact'))->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('project.title')->label(__('filament-tma::projects.tickets.candidates.current_project'))
                    ->placeholder('—')->limit(30)->toggleable(),
                TextColumn::make(TicketResource::TIME_SPENT)->label(__('filament-tma::common.time_spent'))
                    ->state(fn (Ticket $record): ?int => ((int) $record->getAttribute(TicketResource::TIME_SPENT)) ?: null)
                    ->formatStateUsing(fn (int $state): string => Duration::format($state, Duration::AUTO))
                    ->placeholder('—')
                    ->alignEnd()
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy(TicketResource::TIME_SPENT, $direction))
                    ->toggleable(),
                TextColumn::make('created_at')->label(__('filament-tma::tickets.created_at'))->date()->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('last_activity_at')->label(__('filament-tma::common.last_activity'))->since()->sortable(),
            ])
            ->filters([
                // D'office, les tickets sans projet : en prendre un dans un autre projet l'en sort.
                TernaryFilter::make('in_project')->label(__('filament-tma::common.project'))
                    ->placeholder(__('filament-tma::projects.tickets.candidates.any_project'))
                    ->trueLabel(__('filament-tma::projects.tickets.candidates.in_other_project'))
                    ->falseLabel(__('filament-tma::projects.tickets.candidates.without_project'))
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNotNull('project_id'),
                        false: fn (Builder $query): Builder => $query->whereNull('project_id'),
                    )
                    ->default(false),
                StateFusionSelectFilter::make('state')->label(__('filament-tma::common.state'))->multiple(),
                SelectFilter::make('requester_actor_id')->label(__('filament-tma::common.requester'))
                    ->multiple()
                    ->searchable()
                    ->options(fn (): array => self::actors($table, 'requester_actor_id')),
                SelectFilter::make('assignee_actor_id')->label(__('filament-tma::common.support_contact'))
                    ->multiple()
                    ->searchable()
                    ->options(fn (): array => self::actors($table, 'assignee_actor_id')),
                SelectFilter::make('priority')->label(__('filament-tma::common.priority'))->options(Priority::class)->multiple(),
                Filter::make('created_at')
                    ->schema([
                        DatePicker::make('from')->label(__('filament-tma::projects.tickets.candidates.created_from')),
                        DatePicker::make('until')->label(__('filament-tma::projects.tickets.candidates.created_until')),
                    ])
                    ->columns(2)
                    ->columnSpan(2)
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('created_at', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('created_at', '<=', $date)))
                    ->indicateUsing(fn (array $data): array => array_values(array_filter([
                        filled($data['from'] ?? null) ? Indicator::make(__('filament-tma::projects.tickets.candidates.created_since', ['date' => Carbon::parse($data['from'])->isoFormat('LL')]))->removeField('from') : null,
                        filled($data['until'] ?? null) ? Indicator::make(__('filament-tma::projects.tickets.candidates.created_before', ['date' => Carbon::parse($data['until'])->isoFormat('LL')]))->removeField('until') : null,
                    ]))),
                // Le temps passé est ce qui compte d'un ticket dans un projet : ceux qui en ont.
                Filter::make('with_time')->label(__('filament-tma::projects.tickets.candidates.with_time'))->toggle()
                    ->query(fn (Builder $query): Builder => Tma::isMaster()
                        ? $query->whereHas('timeEntries')
                        : $query->where('time_total_minutes', '>', 0)),
            ])
            ->filtersLayout(FiltersLayout::AboveContentCollapsible)
            ->filtersFormColumns(4)
            ->emptyStateIcon('heroicon-o-lifebuoy')
            ->emptyStateHeading(__('filament-tma::projects.tickets.candidates.empty'))
            ->emptyStateDescription(__('filament-tma::projects.tickets.candidates.empty_help'));
    }

    /** Les tickets de l'application du projet qui n'y sont pas : sans projet, ou dans un autre. */
    public static function candidatesFor(Project $project): Builder
    {
        return Ticket::query()
            ->where('source_instance_uid', $project->target_instance_uid)
            ->where(fn (Builder $query): Builder => $query->whereNull('project_id')->orWhere('project_id', '!=', $project->getKey()));
    }

    /** Le projet de l'argument `project`, si l'on peut y ranger des tickets. */
    protected static function project(Table $table): ?Project
    {
        $project = Project::query()->find($table->getArguments()['project'] ?? null);

        return $project instanceof Project && Viewpoint::isSupport() && ProjectResource::canEdit($project) ? $project : null;
    }

    /**
     * Les personnes d'une colonne (`requester_actor_id`, `assignee_actor_id`) des tickets à associer, pour un filtre.
     *
     * @return array<int, string>
     */
    protected static function actors(Table $table, string $column): array
    {
        $project = self::project($table);

        if ($project === null) {
            return [];
        }

        return Actor::query()
            ->whereIn('id', self::candidatesFor($project)->whereNotNull($column)->select($column))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }
}
