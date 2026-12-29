<?php

namespace CharlesStOlive\FilamentTma\Filament\Resources\Tickets\RelationManagers;

use CharlesStOlive\FilamentTma\Contracts\Trackable;
use CharlesStOlive\FilamentTma\Enums\EntryType;
use CharlesStOlive\FilamentTma\Filament\Resources\Tickets\Schemas\TimeEntryForm;
use CharlesStOlive\FilamentTma\Models\Entry;
use CharlesStOlive\FilamentTma\Models\ProjectTask;
use CharlesStOlive\FilamentTma\Models\TimeEntry;
use CharlesStOlive\FilamentTma\Support\Duration;
use CharlesStOlive\FilamentTma\Support\NonBillable;
use CharlesStOlive\FilamentTma\Support\TmaGate;
use CharlesStOlive\FilamentTma\Support\Viewpoint;
use CharlesStOlive\FilamentTma\Sync\TimeTotals;
use CharlesStOlive\FilamentTma\Workflow\Context;
use CharlesStOlive\FilamentTma\Workflow\Timeline;
use CharlesStOlive\FilamentTma\Workflow\TimeLog;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Size;
use Filament\Support\Enums\TextSize;
use Filament\Tables\Actions\HeaderActionsPosition;
use Filament\Tables\Columns\Layout\Split;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Le temps passé sur un ticket ou une tâche projet, dans le maître, pour qui peut le saisir : les totaux, puis une ligne
 * par intervention, avec son jour (qui la range dans son mois), et au besoin le message ou la note sur lequel elle porte.
 * L'option « Non facturable » se pose ici, pour tout le temps de la fiche, et se lit à côté de ses totaux.
 * Une saisie rattachée à une facture est verrouillée. Les autres voient les totaux seuls (`HasInfoPane::timeBlock()`). La liste se range dans le volet de droite
 * de la fiche (`HasInfoPane`).
 */
class TimeEntriesRelationManager extends RelationManager
{
    /** Envoyé à la page à chaque saisie : l'historique montre le nouveau message, et le temps de chaque message. */
    public const TIMELINE_CHANGED = 'tma-timeline-changed';

    protected static string $relationship = 'timeEntries';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('filament-tma::common.time_spent');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return Viewpoint::isSupport() && TmaGate::allows(auth()->user(), TmaGate::TIME, $ownerRecord);
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components(TimeEntryForm::components(fn (): Trackable => $this->getTicket()));
    }

    public function table(Table $table): Table
    {
        // Un seul bloc pour le temps, fait pour le volet de droite de la fiche (voir `HasInfoPane`) : les totaux en tête,
        // puis une ligne par saisie (qui, le jour, combien), et dessous, s'il y en a, le message ou la note sur lequel elle porte.
        return $table
            ->description(fn (): string => self::totals($this->getTicket()))
            ->defaultSort('worked_on', 'desc')
            ->paginationMode(PaginationMode::Simple)
            ->paginated([10])
            ->emptyStateHeading(__('filament-tma::common.no_time_yet'))
            ->emptyStateIcon('heroicon-o-clock')
            ->columns([
                Split::make([
                    TextColumn::make('actor.name')->label(__('filament-tma::common.agent'))->weight(FontWeight::Medium)->limit(24),
                    TextColumn::make('worked_on')->label(__('filament-tma::common.date_on'))->date('d/m')->color('gray')->grow(false),
                    TextColumn::make('minutes')->label(__('filament-tma::common.duration'))
                        ->formatStateUsing(fn (int $state): string => Duration::format($state, Duration::AUTO))
                        ->weight(FontWeight::SemiBold)->alignEnd()->grow(false),
                ]),
                TextColumn::make('details')->label(__('filament-tma::common.detail'))
                    ->state(fn (TimeEntry $record): ?string => collect([
                        $record->entry !== null ? __('filament-tma::common.on_entry', ['entry' => TimeEntryForm::entryLabel($record->entry, short: true)]) : null,
                        $record->isInvoiced() ? __('filament-tma::common.billed') : null,
                    ])->filter()->implode(' · ') ?: null)
                    ->wrap()->color('gray')->size(TextSize::ExtraSmall),
            ])
            // Sous les totaux : le volet est trop étroit pour les mettre à côté.
            ->headerActions([
                Action::make('logTime')
                    ->label(__('filament-tma::common.log_time'))
                    ->icon('heroicon-m-plus')
                    ->size(Size::Small)
                    ->schema(fn (Schema $schema) => $this->form($schema))
                    ->visible(fn (): bool => app(TimeLog::class)->canLog($this->getTicket(), Context::current()))
                    ->action(function (array $data): void {
                        TimeEntryForm::save($this->getTicket(), $data);

                        $this->dispatch(self::TIMELINE_CHANGED);
                    }),
                // L'option vaut pour tout le temps de la fiche, quel que soit son état ; le client voit la mention.
                Action::make('nonBillable')
                    ->label(fn (): string => $this->getTicket()->isNonBillable()
                        ? __('filament-tma::time.billing.make_billable')
                        : __('filament-tma::time.billing.make_not_billable'))
                    ->link()
                    ->color('gray')
                    ->size(Size::Small)
                    ->visible(fn (): bool => app(TimeLog::class)->canSetNonBillable($this->getTicket(), Context::current()))
                    ->requiresConfirmation()
                    ->modalIcon('heroicon-o-banknotes')
                    ->modalDescription(fn (): string => $this->getTicket()->isNonBillable()
                        ? __('filament-tma::time.billing.billable_help')
                        : __('filament-tma::time.billing.not_billable_help'))
                    ->action(function (): void {
                        app(TimeLog::class)->setNonBillable($this->getTicket(), ! $this->getTicket()->isNonBillable(), Context::current());

                        $this->dispatch(self::TIMELINE_CHANGED);
                    }),
            ], position: HeaderActionsPosition::Bottom)
            ->recordActions([
                EditAction::make()
                    ->iconButton()
                    ->tooltip(__('filament-tma::common.edit'))
                    ->hidden(fn (TimeEntry $record): bool => $record->isInvoiced())
                    ->mutateRecordDataUsing(fn (array $data): array => [...$data, ...TimeEntryForm::fill((int) $data['minutes'])])
                    ->mutateDataUsing(function (array $data): array {
                        $ticket = $this->getTicket();
                        $message = TimeEntryForm::message($data);

                        // Un nouveau message écrit en modifiant la saisie : elle porte désormais dessus.
                        if ($message !== null) {
                            $data['entry_id'] = app(Timeline::class)->add($ticket, EntryType::Comment, $message, Context::current())->getKey();
                        }

                        TimeLog::assertEntryOf($ticket, filled($data['entry_id'] ?? null) ? Entry::query()->find($data['entry_id']) : null);

                        return [
                            ...collect($data)->except([TimeEntryForm::DAYS, TimeEntryForm::HOURS, TimeEntryForm::MINUTES, 'message'])->all(),
                            'entry_id' => filled($data['entry_id'] ?? null) ? $data['entry_id'] : null,
                            'minutes' => TimeEntryForm::minutes($data),
                        ];
                    })
                    ->after(fn () => $this->dispatch(self::TIMELINE_CHANGED)),
                DeleteAction::make()
                    ->iconButton()
                    ->tooltip(__('filament-tma::common.delete'))
                    ->hidden(fn (TimeEntry $record): bool => $record->isInvoiced())
                    ->after(fn () => $this->dispatch(self::TIMELINE_CHANGED)),
            ]);
    }

    /**
     * Les totaux, sur une ligne : « Cette tâche : 6 h · Tout le projet : 1,71 j » ; « Ce ticket : 2 h (non facturable) ».
     * Un ticket ou une tâche en `Duration::AUTO`, le projet (une somme) dans l'unité de l'application.
     */
    public static function totals(Trackable $subject): string
    {
        $own = NonBillable::time(Duration::format(TimeTotals::for($subject)['total_minutes'], Duration::AUTO), $subject->isNonBillable());

        if (! $subject instanceof ProjectTask) {
            return __('filament-tma::tickets.time_totals.ticket', ['time' => $own]);
        }

        return $subject->project === null
            ? __('filament-tma::tickets.time_totals.task', ['time' => $own])
            : __('filament-tma::tickets.time_totals.task_and_project', ['time' => $own, 'project' => Duration::format($subject->project->timeTotals()['total_minutes'])]);
    }

    private function getTicket(): Trackable
    {
        /** @var Trackable */
        return $this->getOwnerRecord();
    }
}
