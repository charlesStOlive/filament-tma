<?php

namespace CharlesStOlive\FilamentTma\Filament\Pages;

use BackedEnum;
use Carbon\CarbonImmutable;
use CharlesStOlive\FilamentTma\Contracts\Trackable;
use CharlesStOlive\FilamentTma\Filament\Resources\Tasks\TaskResource;
use CharlesStOlive\FilamentTma\Filament\Resources\Tickets\Schemas\TimeEntryForm;
use CharlesStOlive\FilamentTma\Models\Actor;
use CharlesStOlive\FilamentTma\Models\Instance;
use CharlesStOlive\FilamentTma\Models\ProjectTask;
use CharlesStOlive\FilamentTma\Models\Ticket;
use CharlesStOlive\FilamentTma\Support\Dates;
use CharlesStOlive\FilamentTma\Support\DayFilters;
use CharlesStOlive\FilamentTma\Support\DaySheet;
use CharlesStOlive\FilamentTma\Support\Duration;
use CharlesStOlive\FilamentTma\Support\Help;
use CharlesStOlive\FilamentTma\Support\NonBillable;
use CharlesStOlive\FilamentTma\Support\Terms;
use CharlesStOlive\FilamentTma\Support\TicketUrl;
use CharlesStOlive\FilamentTma\Support\TmaGate;
use CharlesStOlive\FilamentTma\Support\Viewpoint;
use CharlesStOlive\FilamentTma\Workflow\Context;
use CharlesStOlive\FilamentTma\Workflow\TimeLog;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Size;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Attributes\Session;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * « Ma journée » (maître seulement, avec le droit de saisir du temps) : un jour, choisi en haut (‹ ›, Aujourd'hui, le
 * calendrier), et sur ce jour les tickets de TMA et les tâches projet ouverts, que ce soit le tour du Support ou non,
 * ceux clos ou terminés ce jour-là, et ceux où l'on a saisi du temps ce jour-là (`Support\DaySheet`). Chaque ligne dit
 * son temps du jour (le sien), son temps total (de tous), et a deux boutons : **Temps**, la fenêtre de saisie de la
 * fiche (`TimeEntryForm`, au jour montré), et l'œil barré, qui masque la ligne le temps de la session (`$hiddenRows`).
 * Une ligne masquée revient les jours où l'on y a saisi du temps. Une fiche qui a l'option « Non facturable » le dit
 * sous son titre. En bas : le temps du jour et celui du mois, et leur part non facturable.
 *
 * Les filtres (`Support\DayFilters`) se gardent dans la session, comme le reste, et les sommes du bas les suivent :
 * l'application (les applications clientes, c'est-à-dire les connexions, avec le client de chacune), l'état des tickets,
 * celui des tâches (chacun ne touche que les siens), et de date à date, la création et la dernière activité.
 */
class MyDay extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-calendar-days';

    protected static ?string $slug = 'tma/my-day';

    /** Le jour montré (`Y-m-d`), dans l'adresse ; vide ou faux, aujourd'hui. */
    #[Url(as: 'day')]
    public ?string $day = null;

    /** @var array<int, string> les lignes masquées (`ticket-12`, `task-4`), pour la session */
    #[Session(key: 'filament-tma.my-day.hidden')]
    public array $hiddenRows = [];

    /** Montrer aussi les lignes masquées (pour les réafficher). */
    #[Session(key: 'filament-tma.my-day.show-hidden')]
    public bool $showHidden = false;

    /** @var array<string, array<string, mixed>>|null les lignes, le temps d'une requête (masquées comprises) */
    protected ?array $rows = null;

    protected ?DaySheet $sheet = null;

    protected ?DayFilters $filters = null;

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return Viewpoint::isSupport() && $user !== null
            && (TmaGate::allows($user, TmaGate::TIME, new Ticket) || TmaGate::allows($user, TmaGate::TIME, new ProjectTask));
    }

    public static function getNavigationLabel(): string
    {
        return __('filament-tma::day.navigation');
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return config('filament-tma.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        return config('filament-tma.navigation.sort');
    }

    public function getTitle(): string
    {
        return __('filament-tma::day.title');
    }

    public function mount(): void
    {
        $this->day = $this->day()->toDateString();
    }

    /** Le « ? » de l'aide : la section « Ma journée » du temps passé. */
    protected function getHeaderActions(): array
    {
        return [Help::title('tma.temps', __('filament-tma::day.help'))];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    /** Le jour montré ; aujourd'hui si l'adresse n'en donne pas un vrai, ou un jour à venir. */
    public function day(): CarbonImmutable
    {
        $today = static::today();

        if (! is_string($this->day) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->day)) {
            return $today;
        }

        try {
            $day = CarbonImmutable::createFromFormat('!Y-m-d', $this->day);
        } catch (\Throwable) {
            return $today;
        }

        return $day === false || $day->toDateString() !== $this->day || $day->greaterThan($today) ? $today : $day;
    }

    /** Aujourd'hui, pour la personne connectée. */
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(now(Dates::timezone())->toDateString());
    }

    public function showDay(string $day): void
    {
        $this->day = $day;
        $this->day = $this->day()->toDateString();
        $this->refreshRows();
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(function (?array $filters): array {
                $this->applyFilters($filters);

                return $this->visibleRows();
            })
            ->heading(fn (): string => $this->dayLabel())
            ->description(__('filament-tma::day.description'))
            ->paginated(false)
            ->recordUrl(fn (array $record): ?string => $record['url'])
            ->contentFooter(fn (): View => view('filament-tma::day.footer', ['totals' => $this->totals()]))
            ->columns([
                TextColumn::make('title')->label(__('filament-tma::day.columns.item'))
                    ->description(fn (array $record): string => $record['number'].' · '.$record['context'], position: 'above')
                    ->description(fn (array $record): ?HtmlString => $this->notes($record))
                    ->weight(FontWeight::Medium)
                    ->limit(90)
                    ->wrap(),
                TextColumn::make('state')->label(__('filament-tma::common.state'))->badge()
                    ->color(fn (array $record): string => $record['state_color'])
                    ->icon(fn (array $record): ?string => $record['state_icon']),
                TextColumn::make('waiting')->label(__('filament-tma::common.waiting_for'))->badge()->placeholder('—')
                    ->color(fn (array $record): string => $record['waiting'] === __('filament-tma::common.you') ? 'warning' : 'gray'),
                TextColumn::make('day_minutes')->label(__('filament-tma::day.columns.day'))
                    ->state(fn (array $record): ?string => $record['day_minutes'] > 0 ? Duration::format($record['day_minutes'], Duration::AUTO) : null)
                    ->placeholder('—')
                    ->weight(FontWeight::SemiBold)
                    ->alignEnd(),
                TextColumn::make('total_minutes')->label(__('filament-tma::day.columns.total'))
                    ->state(fn (array $record): ?string => $record['total_minutes'] > 0 ? Duration::format($record['total_minutes'], Duration::AUTO) : null)
                    ->placeholder('—')
                    ->color('gray')
                    ->alignEnd(),
            ])
            ->filters([
                SelectFilter::make('instance')->label(__('filament-tma::day.filters.instance'))
                    ->options(fn (): array => static::instanceOptions())
                    ->multiple()
                    ->placeholder(__('filament-tma::day.filters.all_instances'))
                    ->columnSpan(['lg' => 2, '2xl' => 1]),
                SelectFilter::make('ticket_state')->label(__('filament-tma::day.filters.ticket_state'))
                    ->options(fn (): array => DayFilters::ticketStateOptions())
                    ->multiple()
                    ->placeholder(__('filament-tma::day.filters.all_states'))
                    ->columnSpan(['lg' => 2, '2xl' => 1]),
                SelectFilter::make('task_state')->label(__('filament-tma::day.filters.task_state'))
                    ->options(fn (): array => DayFilters::taskStateOptions())
                    ->multiple()
                    ->placeholder(__('filament-tma::day.filters.all_states'))
                    ->columnSpan(['lg' => 2, '2xl' => 1]),
                static::periodFilter('created'),
                static::periodFilter('activity'),
            ])
            ->filtersLayout(FiltersLayout::AboveContent)
            ->filtersFormColumns(['sm' => 2, 'lg' => 6, '2xl' => 7])
            ->deferFilters(false)
            ->persistFiltersInSession()
            ->headerActions([
                Action::make('previousDay')
                    ->label(__('filament-tma::day.previous'))
                    ->tooltip(__('filament-tma::day.previous'))
                    ->iconButton()
                    ->icon('heroicon-m-chevron-left')
                    ->action(fn () => $this->showDay($this->day()->subDay()->toDateString())),
                Action::make('today')
                    ->label(__('filament-tma::day.today'))
                    ->button()
                    ->outlined()
                    ->color('gray')
                    ->size(Size::Small)
                    ->disabled(fn (): bool => $this->day()->equalTo(static::today()))
                    ->action(fn () => $this->showDay(static::today()->toDateString())),
                Action::make('nextDay')
                    ->label(__('filament-tma::day.next'))
                    ->tooltip(__('filament-tma::day.next'))
                    ->iconButton()
                    ->icon('heroicon-m-chevron-right')
                    ->disabled(fn (): bool => $this->day()->greaterThanOrEqualTo(static::today()))
                    ->action(fn () => $this->showDay($this->day()->addDay()->toDateString())),
                // Le calendrier s'ouvre sous l'icône, sans fenêtre ; le jour choisi appelle `showDay()`.
                Action::make('pickDay')
                    ->label(__('filament-tma::day.pick'))
                    ->view('filament-tma::day.picker', fn (): array => ['max' => static::today()->toDateString()]),
                Action::make('toggleHidden')
                    ->label(fn (): string => $this->showHidden
                        ? __('filament-tma::day.hide_hidden')
                        : trans_choice('filament-tma::day.show_hidden', $this->hiddenCount(), ['n' => $this->hiddenCount()]))
                    ->icon(fn (): string => $this->showHidden ? 'heroicon-m-eye-slash' : 'heroicon-m-eye')
                    ->link()
                    ->color('gray')
                    ->size(Size::Small)
                    ->visible(fn (): bool => $this->showHidden || $this->hiddenCount() > 0)
                    ->action(function (): void {
                        $this->showHidden = ! $this->showHidden;
                        $this->refreshRows();
                    }),
            ])
            ->recordActions([
                Action::make('logTime')
                    ->label(__('filament-tma::day.log'))
                    ->tooltip(__('filament-tma::common.log_time'))
                    ->icon('heroicon-m-plus')
                    ->button()
                    ->outlined()
                    ->size(Size::Small)
                    ->visible(fn (array $record): bool => $record['can_log'])
                    ->modalHeading(fn (array $record): string => __('filament-tma::day.log_heading', ['item' => $record['number'].' '.Str::limit($record['title'], 50)]))
                    ->modalDescription(fn (array $record): string => $record['context'])
                    ->modalSubmitActionLabel(__('filament-tma::common.log_time'))
                    ->fillForm(fn (): array => ['worked_on' => $this->day()->toDateString()])
                    ->schema(fn (array $record): array => TimeEntryForm::components(fn (): Trackable => $this->subject($record)))
                    ->action(function (array $record, array $data, Action $action): void {
                        $time = TimeEntryForm::save($this->subject($record), $data);

                        $action->successNotificationTitle(__('filament-tma::day.logged', [
                            'time' => Duration::format($time->minutes, Duration::AUTO),
                            'item' => $record['number'],
                        ]));
                        $action->success();
                        $this->refreshRows();
                    }),
                Action::make('hide')
                    ->label(fn (array $record): string => $record['hidden'] ? __('filament-tma::day.unhide') : __('filament-tma::day.hide'))
                    ->tooltip(fn (array $record): string => $record['hidden'] ? __('filament-tma::day.unhide') : __('filament-tma::day.hide_help'))
                    ->icon(fn (array $record): string => $record['hidden'] ? 'heroicon-m-eye' : 'heroicon-m-eye-slash')
                    ->iconButton()
                    ->color('gray')
                    ->action(function (array $record): void {
                        $this->hiddenRows = $record['hidden']
                            ? array_values(array_diff($this->hiddenRows, [$record['key']]))
                            : array_values(array_unique([...$this->hiddenRows, $record['key']]));
                        $this->refreshRows();
                    }),
            ])
            ->emptyStateIcon('heroicon-o-calendar-days')
            ->emptyStateHeading(__('filament-tma::day.empty'))
            ->emptyStateDescription(fn (): string => $this->totals()['line']);
    }

    /** « Lundi 15 décembre 2026 ». */
    public function dayLabel(): string
    {
        return Str::ucfirst($this->day()->locale(app()->getLocale())->isoFormat('dddd D MMMM YYYY'));
    }

    /**
     * Les sommes du bas : le temps du jour (en heures) et celui du mois (dans l'unité des sommes), avec leur part non
     * facturable : « 5 h (dont 1 h non facturable) ».
     *
     * @return array{day: string, month: string, month_label: string, line: string}
     */
    public function totals(): array
    {
        $day = NonBillable::sum($this->sheet()->dayMinutes(), $this->sheet()->dayMinutes(nonBillable: true), Duration::HOURS);
        $month = NonBillable::sum($this->sheet()->monthMinutes(), $this->sheet()->monthMinutes(nonBillable: true));
        $monthLabel = Str::ucfirst($this->day()->locale(app()->getLocale())->isoFormat('MMMM YYYY'));

        return [
            'day' => $day,
            'month' => $month,
            'month_label' => $monthLabel,
            'line' => __('filament-tma::day.totals_line', ['day' => $day, 'month_label' => $monthLabel, 'month' => $month]),
        ];
    }

    /** Sous le titre d'une ligne : « Non facturable », « Masquée pour la session ». */
    protected function notes(array $record): ?HtmlString
    {
        $notes = array_filter([
            $record['non_billable'] ? NonBillable::mark(__('filament-tma::common.not_billable')) : null,
            $record['hidden'] ? e(__('filament-tma::day.hidden_row')) : null,
        ]);

        return $notes === [] ? null : new HtmlString(implode(' · ', $notes));
    }

    /** Les lignes montrées : sans les masquées, sauf si on les montre ou qu'on y a saisi du temps ce jour-là. */
    public function visibleRows(): array
    {
        return array_filter($this->rows(), fn (array $row): bool => $this->showHidden || ! $row['hidden'] || $row['day_minutes'] > 0);
    }

    /** Les lignes masquées qu'on ne voit pas. */
    public function hiddenCount(): int
    {
        return count(array_filter($this->rows(), fn (array $row): bool => $row['hidden'] && $row['day_minutes'] === 0));
    }

    /** @return array<string, string> les applications clientes : « EDM — Desapp » */
    public static function instanceOptions(): array
    {
        return Instance::query()->orderBy('name')->get()
            ->mapWithKeys(fn (Instance $instance): array => [$instance->uid => collect([$instance->short_name, $instance->name])->filter()->unique()->implode(' — ')])
            ->all();
    }

    /** Une période, de date à date (`created`, `activity`) : l'une des deux dates suffit. */
    protected static function periodFilter(string $name): Filter
    {
        $label = fn (string $field, ?string $date = null): string => $date === null
            ? __("filament-tma::day.filters.{$name}_{$field}")
            : __("filament-tma::day.filters.{$name}_{$field}_date", ['date' => CarbonImmutable::parse($date)->format('d/m/Y')]);

        return Filter::make($name)
            ->schema([
                DatePicker::make('from')->label($label('from')),
                DatePicker::make('until')->label($label('until')),
            ])
            ->columns(['default' => 2])
            ->columnSpan(['sm' => 2, 'lg' => 3, '2xl' => 2])
            ->indicateUsing(fn (array $data): array => collect(['from', 'until'])
                ->filter(fn (string $field): bool => DayFilters::date($data[$field] ?? null) !== null)
                ->map(fn (string $field): Indicator => Indicator::make($label($field, DayFilters::date($data[$field])))->removeField($field))
                ->values()
                ->all());
    }

    protected function applyFilters(?array $filters): void
    {
        $filters = DayFilters::fromTable($filters);

        if ($this->filters === null || $filters != $this->filters) {
            $this->filters = $filters;
            $this->rows = null;
            $this->sheet = null;
        }
    }

    protected function sheet(): DaySheet
    {
        if ($this->sheet === null) {
            $this->applyFilters($this->tableFilters);
        }

        return $this->sheet ??= new DaySheet($this->day(), Actor::idsFor(auth()->user()), $this->filters, Dates::timezone());
    }

    /** @return array<string, array<string, mixed>> */
    protected function rows(): array
    {
        if ($this->rows !== null) {
            return $this->rows;
        }

        $context = Context::current();
        $user = auth()->user();
        $timeLog = app(TimeLog::class);

        return $this->rows = $this->sheet()->items()
            ->map(function (array $item) use ($context, $user, $timeLog): array {
                /** @var Ticket|ProjectTask $subject */
                $subject = $item['subject'];
                $key = $subject->kind().'-'.$subject->getKey();

                return [
                    'key' => $key,
                    'kind' => $subject->kind(),
                    'id' => $subject->getKey(),
                    'number' => $subject->number,
                    'title' => $subject->title,
                    'context' => $this->context($subject),
                    'sort' => $this->sortKey($subject),
                    'state' => $subject->state->getLabel(),
                    'state_color' => $subject->state->getColor(),
                    'state_icon' => $subject->state->getIcon(),
                    'waiting' => $subject instanceof Ticket ? $subject->waitingOnFor($user) : null,
                    'day_minutes' => $item['day'],
                    'total_minutes' => $item['total'],
                    'non_billable' => $subject->isNonBillable(),
                    'hidden' => in_array($key, $this->hiddenRows, true),
                    'can_log' => $timeLog->canLog($subject, $context),
                    'url' => $this->url($subject),
                ];
            })
            ->sortBy('sort', SORT_NATURAL | SORT_FLAG_CASE)
            ->keyBy('key')
            ->all();
    }

    /** « EDM · TMA », « EDM · TMA · Refonte » (un ticket rangé dans un projet), « EDM · Refonte » (une tâche). */
    protected function context(Ticket|ProjectTask $subject): string
    {
        return collect([
            Terms::clientOrInstance($subject->clientInstanceUid()),
            $subject instanceof Ticket ? __('filament-tma::day.tma') : null,
            $subject->project?->title,
        ])->filter()->implode(' · ');
    }

    /** Par application, la TMA puis les projets (par titre), et par numéro. */
    protected function sortKey(Ticket|ProjectTask $subject): string
    {
        return implode('|', [
            Terms::clientOrInstance($subject->clientInstanceUid()),
            $subject instanceof Ticket ? '0' : '1'.($subject->project?->title ?? ''),
            $subject->number,
        ]);
    }

    protected function url(Ticket|ProjectTask $subject): ?string
    {
        if ($subject instanceof Ticket) {
            return TicketUrl::view($subject);
        }

        return TaskResource::canView($subject) ? TaskResource::getUrl('view', ['record' => $subject]) : null;
    }

    /** Le ticket ou la tâche d'une ligne. */
    protected function subject(array $record): Trackable
    {
        $query = $record['kind'] === 'ticket' ? Ticket::query() : ProjectTask::query();

        /** @var Trackable */
        return $query->findOrFail($record['id']);
    }

    /** Après un changement (jour, saisie, ligne masquée) : les lignes et les sommes se refont. */
    protected function refreshRows(): void
    {
        $this->rows = null;
        $this->sheet = null;
        $this->flushCachedTableRecords();
    }
}
