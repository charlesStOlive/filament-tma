<?php

namespace CharlesStOlive\FilamentTma\Filament\Widgets;

use CharlesStOlive\FilamentTma\Contracts\Trackable;
use CharlesStOlive\FilamentTma\Filament\Resources\Projects\ProjectResource;
use CharlesStOlive\FilamentTma\Filament\Resources\Tickets\TicketResource;
use CharlesStOlive\FilamentTma\Models\Project;
use CharlesStOlive\FilamentTma\Models\ProjectTask;
use CharlesStOlive\FilamentTma\Models\Ticket;
use CharlesStOlive\FilamentTma\Models\TimeEntry;
use CharlesStOlive\FilamentTma\Support\CopyableTable;
use CharlesStOlive\FilamentTma\Support\Dates;
use CharlesStOlive\FilamentTma\Support\Duration;
use CharlesStOlive\FilamentTma\Support\NonBillable;
use CharlesStOlive\FilamentTma\Support\Terms;
use CharlesStOlive\FilamentTma\Support\Tma;
use CharlesStOlive\FilamentTma\Support\TmaGate;
use CharlesStOlive\FilamentTma\Support\Viewpoint;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Size;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Js;
use Illuminate\Support\Str;

/**
 * Le tableau de bord : le suivi des temps, en deux affichages (un groupe de boutons dans l'en-tête, comme
 * `MySupportWidget`) :
 *
 * - **Par mois** (`BY_MONTH`) : le temps d'un mois (le mois en cours d'abord, puis le précédent, le suivant). Une ligne
 *   pour la TMA (dans le maître, une par application cliente), tous ses tickets compris, puis une par projet, ses
 *   tâches seules ; sous chacune, en petit, ses tickets ou ses tâches et leur temps du mois. Pour un projet, en plus,
 *   son temps cumulé et sa fourchette ; « (hors tickets de TMA) » s'il a des tickets, comptés dans la TMA.
 * - **Par projet** (`BY_PROJECT`) : les derniers projets où du temps a été passé (`LAST_PROJECTS`), sur leurs tâches ou
 *   leurs tickets de TMA, sans la ligne de la TMA, avec leur temps de tous les mois (tickets compris) et leur
 *   fourchette, qui se compare à ce total ; sous chacun, en petit, ses tickets de TMA sur une ligne, sans mois,
 *   « TMA (DES-0012 Export, DES-0015 Relance) · 3 h », puis une ligne par mois : ses tâches (le numéro et le début du
 *   titre) et le temps du mois, « Octobre 2026 (T-0001 Maquettes, T-0002 Export) · 5 h ».
 *
 * Les sommes (une ligne du tableau, le cumul, le total) sont en jours quel que soit `time.display_unit`, un ticket, une
 * tâche ou un mois sous une ligne en `Duration::AUTO` (jours, heures ou minutes selon sa durée). Le bouton « Copier »
 * met le tableau montré dans le presse-papiers, en HTML ou en Markdown (`Support\CopyableTable`), le détail de chaque
 * ligne compris.
 *
 * Un ticket ou une tâche qui a l'option « Non facturable » le dit, partout où il est nommé ; chaque somme dit sa part non
 * facturable (« dont 2 h non facturable »). L'état n'y est pour rien.
 *
 * Tous les temps, quels que soient les destinataires : le widget ne s'affiche qu'avec le droit
 * `tma.task.time-report`. Les temps viennent des saisies dans le maître, des totaux reçus chez le client
 * (`time_by_month`).
 */
class TimeReportWidget extends TableWidget
{
    public const BY_MONTH = 'month';

    public const BY_PROJECT = 'project';

    /** Les projets de `BY_PROJECT` : les plus récemment travaillés. */
    public const LAST_PROJECTS = 5;

    /** Les tickets ou les tâches nommés sous une ligne (par projet, dans un mois), avant « et N autres ». */
    public const ITEMS = 5;

    /** Les mois sous une ligne de `BY_PROJECT`, avant « N mois plus tôt ». */
    public const MONTHS = 6;

    /** Le début du titre d'un ticket ou d'une tâche, dans un mois de `BY_PROJECT`. */
    protected const TITLE_START = 20;

    /** L'unité des sommes : une ligne, le cumul d'un projet, le total du mois (« 1,75 j »). */
    protected const SUM_UNIT = Duration::DAYS;

    /** L'unité d'un ticket, d'une tâche ou d'un mois, sous une ligne : « 1,2 j », « 2,5 h », « 30 min ». */
    protected const ITEM_UNIT = Duration::AUTO;

    protected static ?int $sort = 21;

    /** L'affichage (`BY_MONTH`, `BY_PROJECT`). */
    public string $mode = self::BY_MONTH;

    /** Le mois suivi (`Y-m`). */
    public string $month = '';

    /** @var array<string, array<string, mixed>>|null les lignes du mois, le temps d'une requête */
    protected ?array $rows = null;

    /** @var array<string, array<string, mixed>>|null les lignes de `BY_PROJECT`, le temps d'une requête */
    protected ?array $projectRows = null;

    public static function canView(): bool
    {
        return TmaGate::allows(auth()->user(), TmaGate::TIME_REPORT, new ProjectTask);
    }

    public function mount(): void
    {
        $this->month = static::currentMonth();
    }

    public function updatedMonth(): void
    {
        $this->rows = null;
    }

    /** Un autre affichage (la propriété vient du navigateur : par mois si elle n'en est pas un). */
    public function updatedMode(): void
    {
        if (! in_array($this->mode, [self::BY_MONTH, self::BY_PROJECT], true)) {
            $this->mode = self::BY_MONTH;
        }

        $this->flushCachedTableRecords();
    }

    public function byProject(): bool
    {
        return $this->mode === self::BY_PROJECT;
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->records())
            ->heading(__('filament-tma::widgets.time_report.heading'))
            ->description(fn (): ?string => $this->records() === [] && $this->byProject() ? null : $this->caption())
            ->paginated(false)
            ->recordUrl(fn (array $record): ?string => $record['url'])
            ->columns([
                TextColumn::make('title')->label(fn (): string => $this->scopeLabel())
                    ->formatStateUsing(fn (string $state, array $record): string|HtmlString => ($record['note'] ?? null) === null ? $state
                        : new HtmlString(e($state).' <span style="font-weight: 400; color: var(--gray-500);">('.e($record['note']).')</span>'))
                    ->description(fn (array $record): ?string => $record['context'], position: 'above')
                    ->description(fn (array $record): HtmlString => $this->items($record))
                    ->weight(FontWeight::Medium)
                    ->wrap(),
                TextColumn::make('minutes')
                    ->label(fn (): string => $this->minutesLabel())
                    ->formatStateUsing(fn (int $state): string => Duration::format($state, self::SUM_UNIT))
                    ->description(fn (array $record): ?HtmlString => ($share = NonBillable::share(static::nonBillable($this->itemsIn($record)), $record['minutes'], self::SUM_UNIT)) === null ? null : new HtmlString(NonBillable::mark($share)))
                    ->weight(FontWeight::SemiBold)
                    ->alignEnd(),
                TextColumn::make('total')->label(fn (): string => $this->totalLabel())
                    ->state(fn (array $record): ?string => $this->cumulative($record))
                    ->color(fn (array $record): ?string => $record['over'] ? 'danger' : 'gray')
                    ->placeholder('—')
                    ->alignEnd(),
            ])
            ->headerActions([
                ActionGroup::make([
                    $this->modeAction(self::BY_MONTH, __('filament-tma::widgets.time_report.by_month'), 'heroicon-m-calendar-days'),
                    $this->modeAction(self::BY_PROJECT, __('filament-tma::widgets.time_report.by_project'), 'heroicon-m-rectangle-stack'),
                ])->buttonGroup(),
                Action::make('previousMonth')
                    ->label(__('filament-tma::widgets.time_report.previous'))
                    ->tooltip(__('filament-tma::widgets.time_report.previous'))
                    ->iconButton()
                    ->icon('heroicon-m-chevron-left')
                    ->disabled(fn (): bool => ! $this->hasMonthBefore())
                    ->visible(fn (): bool => ! $this->byProject())
                    ->action(fn () => $this->showMonth($this->shiftMonth(-1))),
                Action::make('currentMonth')
                    ->label(fn (): string => $this->monthLabel())
                    ->tooltip(__('filament-tma::widgets.time_report.current'))
                    ->button()
                    ->outlined()
                    ->color('gray')
                    ->size(Size::Small)
                    ->visible(fn (): bool => ! $this->byProject())
                    ->action(fn () => $this->showMonth(static::currentMonth())),
                Action::make('nextMonth')
                    ->label(__('filament-tma::widgets.time_report.next'))
                    ->tooltip(__('filament-tma::widgets.time_report.next'))
                    ->iconButton()
                    ->icon('heroicon-m-chevron-right')
                    ->disabled(fn (): bool => $this->month() >= static::currentMonth())
                    ->visible(fn (): bool => ! $this->byProject())
                    ->action(fn () => $this->showMonth($this->shiftMonth(1))),
                ActionGroup::make([
                    Action::make('copyHtml')->label(__('filament-tma::widgets.time_report.copy_html'))
                        ->icon('heroicon-m-code-bracket')
                        ->alpineClickHandler(fn (): string => $this->copyJs(html: true)),
                    Action::make('copyMarkdown')->label(__('filament-tma::widgets.time_report.copy_markdown'))
                        ->icon('heroicon-m-hashtag')
                        ->alpineClickHandler(fn (): string => $this->copyJs(html: false)),
                ])
                    ->label(__('filament-tma::widgets.time_report.copy'))
                    ->tooltip(__('filament-tma::widgets.time_report.copy'))
                    ->icon('heroicon-m-clipboard-document')
                    ->iconButton()
                    ->color('gray')
                    ->visible(fn (): bool => $this->records() !== []),
            ])
            ->emptyStateIcon('heroicon-o-clock')
            ->emptyStateHeading(fn (): string => $this->byProject()
                ? __('filament-tma::widgets.time_report.empty_projects')
                : __('filament-tma::widgets.time_report.empty', ['month' => mb_strtolower($this->monthLabel())]))
            ->emptyStateDescription(null);
    }

    /** Un bouton du groupe d'affichages : en couleur quand il est montré. */
    protected function modeAction(string $mode, string $label, string $icon): Action
    {
        return Action::make($mode.'Mode')
            ->label($label)
            ->icon($icon)
            ->size(Size::Small)
            ->color(fn (): string => $this->mode === $mode ? 'primary' : 'gray')
            ->action("\$set('mode', '{$mode}')");
    }

    /** @return array<string, array<string, mixed>> les lignes de l'affichage montré */
    public function records(): array
    {
        return $this->byProject() ? $this->projectRows() : $this->rows();
    }

    /** « TMA et projets », ou par projet « Projets ». */
    protected function scopeLabel(): string
    {
        return $this->byProject() ? __('filament-tma::widgets.time_report.projects') : __('filament-tma::widgets.time_report.scope');
    }

    /** « Temps du mois », ou par projet « Temps total ». */
    protected function minutesLabel(): string
    {
        return $this->byProject() ? __('filament-tma::widgets.time_report.total_time') : __('filament-tma::widgets.time_report.month_time');
    }

    /** « Cumul / fourchette », ou par projet « Fourchette » (le temps total est déjà à côté). */
    protected function totalLabel(): string
    {
        return $this->byProject() ? __('filament-tma::widgets.time_report.estimate') : __('filament-tma::widgets.time_report.cumulative');
    }

    /** Les tickets et les tâches d'une ligne du tableau, tous mois confondus. */
    protected function itemsIn(array $record): array
    {
        return $this->byProject()
            ? [...($record['tma']['items'] ?? []), ...collect($record['months'])->flatMap(fn (array $spent): array => $spent['items'])->values()->all()]
            : $record['items'];
    }

    /**
     * Le temps de ceux de ces tickets et de ces tâches qui ont l'option « Non facturable ».
     *
     * @param  array<int, array{number: string, title: string, minutes: int, non_billable: bool}>  $items
     */
    protected static function nonBillable(array $items): int
    {
        return (int) collect($items)->where('non_billable', true)->sum('minutes');
    }

    /**
     * La phrase sous le titre : « Octobre 2026 : 1,75 j (dont 0,5 j non facturable) au total. », ou le total des derniers
     * projets.
     */
    protected function caption(): string
    {
        $records = collect($this->records());
        $total = NonBillable::sum((int) $records->sum('minutes'), static::nonBillable($records->flatMap(fn (array $record): array => $this->itemsIn($record))->values()->all()), self::SUM_UNIT);

        return $this->byProject()
            ? __('filament-tma::widgets.time_report.projects_total', ['total' => $total])
            : __('filament-tma::widgets.time_report.total', ['month' => $this->monthLabel(), 'total' => $total]);
    }

    /** Le cumul d'un projet, et sa fourchette : « 1,93 j / 1–2 j » ; par projet, la fourchette seule. */
    protected function cumulative(array $record): ?string
    {
        if ($this->byProject()) {
            return $record['estimate'];
        }

        return $record['total'] === null ? null
            : Duration::format($record['total'], self::SUM_UNIT).($record['estimate'] !== null ? ' / '.$record['estimate'] : '');
    }

    public function showMonth(string $month): void
    {
        $this->month = $month;
        $this->rows = null;
        $this->flushCachedTableRecords();
    }

    /**
     * Le tableau montré, à copier : une ligne en gras pour la TMA ou un projet, puis tous ses tickets ou ses tâches (pas
     * seulement les `ITEMS` premiers) ; par projet, tous ses mois, et dans chacun ses tâches, titres entiers.
     */
    public function copyableTable(): CopyableTable
    {
        $table = new CopyableTable(__('filament-tma::widgets.time_report.heading'), $this->caption(), [
            ['label' => $this->scopeLabel()],
            ['label' => $this->minutesLabel(), 'end' => true],
            ['label' => $this->totalLabel(), 'end' => true],
        ]);

        foreach ($this->records() as $row) {
            $title = $row['title'].(($row['note'] ?? null) !== null ? ' ('.$row['note'].')' : '');
            $table->row([$title.($row['context'] !== null ? ' · '.$row['context'] : ''), NonBillable::sum($row['minutes'], static::nonBillable($this->itemsIn($row)), self::SUM_UNIT), $this->cumulative($row)], strong: true);

            if ($this->byProject()) {
                $lines = [
                    ...($row['tma'] !== null ? [__('filament-tma::widgets.time_report.tma') => $row['tma']] : []),
                    ...collect($row['months'])->mapWithKeys(fn (array $spent, string $month): array => [static::monthName($month) => $spent])->all(),
                ];

                foreach ($lines as $label => $spent) {
                    $items = collect($spent['items'])->map(fn (array $item): string => static::fullName($item))->implode(', ');
                    $table->row([$label.' ('.$items.')', NonBillable::sum($spent['minutes'], static::nonBillable($spent['items']), self::ITEM_UNIT), null], indent: true);
                }

                continue;
            }

            foreach ($row['items'] as $item) {
                $table->row([static::fullName($item), Duration::format($item['minutes'], self::ITEM_UNIT), null], indent: true);
            }
        }

        return $table;
    }

    /** « DES-0012 Export des dons », « DES-0012 Export des dons – non facturable ». */
    protected static function fullName(array $item): string
    {
        return $item['number'].' '.$item['title'].($item['non_billable'] ? ' – '.__('filament-tma::common.not_billable_inline') : '');
    }

    /**
     * Le clic d'un bouton « Copier » : le tableau, préparé à l'affichage, part dans le presse-papiers sans appel au
     * serveur (le navigateur n'accepte la copie que pendant le clic). En HTML, deux versions : le tableau, pour ce qui
     * lit le HTML (un courriel, un document), et son code pour le reste ; en Markdown, le code.
     */
    protected function copyJs(bool $html): string
    {
        $table = $this->copyableTable();
        $text = Js::from($html ? $table->html() : $table->markdown());
        $copied = Js::from(__('filament-tma::widgets.time_report.copied'));
        $failed = Js::from(__('filament-tma::widgets.time_report.copy_failed'));
        $write = $html
            ? "typeof ClipboardItem === 'undefined' ? window.navigator.clipboard.writeText(text) : window.navigator.clipboard.write([new ClipboardItem({ 'text/html': new Blob([text], { type: 'text/html' }), 'text/plain': new Blob([text], { type: 'text/plain' }) })])"
            : 'window.navigator.clipboard.writeText(text)';

        return <<<JS
            const text = {$text}
            try {
                await ({$write})
                new FilamentNotification().title({$copied}).success().send()
            } catch (error) {
                new FilamentNotification().title({$failed}).danger().send()
            }
            JS;
    }

    /**
     * Les lignes du mois (`grouped()`).
     *
     * @return array<string, array{title: string, note: ?string, context: ?string, minutes: int, items: array<int, array{number: string, title: string, minutes: int, non_billable: bool}>, total: ?int, estimate: ?string, over: bool, url: ?string}>
     */
    public function rows(): array
    {
        return $this->rows ??= $this->grouped($this->spent(Ticket::class), $this->spent(ProjectTask::class, ['project.targetInstance']));
    }

    /**
     * Les lignes de `BY_PROJECT` : les `LAST_PROJECTS` projets les plus récemment travaillés (une tâche ou un ticket de
     * TMA du projet), le plus récent d'abord, sans la ligne de la TMA ; chacun avec son temps de tous les mois, tickets
     * compris (la fourchette se compare à lui) et, sous lui, ses tickets (`tma`, sans mois) puis ses mois de tâches
     * (`monthsOf()`).
     *
     * @return array<string, array{title: string, context: ?string, minutes: int, tma: array{minutes: int, items: array<int, array{number: string, title: string, minutes: int, non_billable: bool}>}|null, months: array<string, array{minutes: int, items: array<int, array{number: string, title: string, minutes: int, non_billable: bool}>}>, estimate: ?string, over: bool, url: ?string}>
     */
    public function projectRows(): array
    {
        return $this->projectRows ??= $this->monthlySpent(ProjectTask::class)
            ->concat($this->monthlySpent(Ticket::class))
            ->groupBy(fn (array $spent): string => 'project-'.($spent['subject']->project_id ?? 0))
            ->sortByDesc(fn (Collection $spent): string => (string) $spent->max('recency'))
            ->take(self::LAST_PROJECTS)
            ->map(function (Collection $spent): array {
                [$tickets, $tasks] = $spent->partition(fn (array $spent): bool => $spent['subject'] instanceof Ticket);
                $months = $this->monthsOf($tasks);
                $tma = $this->tmaOf($tickets);
                $minutes = (int) array_sum(array_column($months, 'minutes')) + ($tma['minutes'] ?? 0);

                return [...$this->projectRow($spent->first()['subject']->project, $minutes), 'minutes' => $minutes, 'tma' => $tma, 'months' => $months];
            })
            ->all();
    }

    /**
     * La TMA d'abord (une ligne par application dans le maître), tous ses tickets compris, ceux rangés dans un projet
     * aussi ; puis les projets, leurs tâches seules, du plus de temps au moins ; sous chaque ligne, ses tickets ou ses
     * tâches.
     *
     * @param  Collection<int, array{subject: Ticket, minutes: int}>  $tickets
     * @param  Collection<int, array{subject: ProjectTask, minutes: int}>  $tasks
     * @return array<string, array{title: string, note: ?string, context: ?string, minutes: int, items: array<int, array{number: string, title: string, minutes: int, non_billable: bool}>, total: ?int, estimate: ?string, over: bool, url: ?string}>
     */
    protected function grouped(Collection $tickets, Collection $tasks): array
    {
        $tma = $tickets->groupBy(fn (array $spent): string => $spent['subject']->source_instance_uid)
            ->map(fn (Collection $spent, string $uid): array => [
                'title' => __('filament-tma::widgets.time_report.tma'),
                'note' => null,
                'context' => Viewpoint::isSupport() ? Terms::clientOrInstance($uid) : null,
                'minutes' => (int) $spent->sum('minutes'),
                'items' => $this->itemsOf($spent),
                'total' => null,
                'estimate' => null,
                'over' => false,
                'url' => TicketResource::canViewAny() ? TicketResource::getUrl('index') : null,
            ])
            ->sortByDesc('minutes')
            ->mapWithKeys(fn (array $row, string $uid): array => ['tma-'.$uid => $row]);

        // Les projets qui ont des tickets de TMA : leur temps est dans la TMA, on le dit.
        $withTickets = Ticket::query()->whereNotNull('project_id')->distinct()->pluck('project_id')->flip();

        $projects = $tasks->groupBy(fn (array $spent): string => (string) ($spent['subject']->project_id ?? 0))
            ->map(function (Collection $spent) use ($withTickets): array {
                /** @var Project|null $project */
                $project = $spent->first()['subject']->project;
                $total = $project?->timeTotals()['total_minutes'];

                return [
                    ...$this->projectRow($project, (int) $total),
                    'note' => $project !== null && $withTickets->has($project->getKey()) ? __('filament-tma::widgets.time_report.without_tma_tickets') : null,
                    'minutes' => (int) $spent->sum('minutes'),
                    'items' => $this->itemsOf($spent),
                    'total' => $total,
                ];
            })
            ->sortByDesc('minutes')
            ->mapWithKeys(fn (array $row, string $id): array => ['project-'.$id => $row]);

        return [...$tma->all(), ...$projects->all()];
    }

    /**
     * Une ligne d'un projet, sans ses temps : sa fourchette, en rouge si son temps total la dépasse.
     *
     * @return array{title: string, context: ?string, estimate: ?string, over: bool, url: ?string}
     */
    protected function projectRow(?Project $project, int $total): array
    {
        return [
            'title' => $project?->title ?? __('filament-tma::common.no_project'),
            'context' => Viewpoint::isSupport() ? $project?->targetInstance?->name : null,
            'estimate' => $project?->estimateLabel(),
            'over' => $project !== null && $project->isOverEstimate($total),
            'url' => $project !== null && ProjectResource::canView($project) ? ProjectResource::getUrl('view', ['record' => $project]) : null,
        ];
    }

    /**
     * Pour `BY_PROJECT` : toutes les tâches, ou tous les tickets rangés dans un projet, où du temps a été passé (pas
     * ceux supprimés), et leur temps mois par mois : dans le maître, d'après les saisies ; chez le client, d'après les
     * totaux reçus. `recency` range du plus récemment travaillé au moins (maître : le dernier jour saisi, puis la
     * dernière saisie ; client : le dernier mois, puis la dernière activité).
     *
     * @param  class-string<ProjectTask|Ticket>  $model
     * @return Collection<int, array{subject: ProjectTask|Ticket, by_month: array<string, int>, recency: string}>
     */
    protected function monthlySpent(string $model): Collection
    {
        $inProject = fn (Builder $query): Builder => $model === Ticket::class ? $query->whereNotNull('project_id') : $query;
        $query = $inProject($model::query()->with('project.targetInstance'));

        if (! Tma::isMaster()) {
            return $query->whereNotNull('time_by_month')->get()
                ->map(fn (Trackable $subject): array => [
                    'subject' => $subject,
                    'by_month' => array_filter(array_map('intval', (array) $subject->time_by_month)),
                    'recency' => sprintf('%s %010d', collect((array) $subject->time_by_month)->filter()->keys()->max(), $subject->last_activity_at?->getTimestamp() ?? 0),
                ])
                ->filter(fn (array $spent): bool => $spent['by_month'] !== [])
                ->values();
        }

        $days = TimeEntry::query()
            ->whereHasMorph('subject', [$model], fn (Builder $subject): Builder => $inProject($subject))
            ->select(['subject_id', 'worked_on'])
            ->selectRaw('sum(minutes) as minutes, max(created_at) as last_created_at')
            ->groupBy('subject_id', 'worked_on')
            ->get()
            ->groupBy('subject_id');

        $subjects = $query->whereKey($days->keys()->all())->get()->keyBy(fn (Trackable $subject): int => $subject->getKey());

        return $days
            ->map(fn (Collection $days, int $id): array => [
                'subject' => $subjects[$id] ?? null,
                'by_month' => $days->groupBy(fn (TimeEntry $day): string => $day->worked_on->format('Y-m'))
                    ->map(fn (Collection $days): int => (int) $days->sum('minutes'))
                    ->filter()
                    ->all(),
                'recency' => (string) $days->max(fn (TimeEntry $day): string => $day->worked_on->toDateString().' '.$day->last_created_at),
            ])
            ->filter(fn (array $spent): bool => $spent['subject'] !== null && $spent['by_month'] !== [])
            ->values();
    }

    /**
     * Les mois d'une ligne de `BY_PROJECT`, du plus ancien au plus récent : leur temps et leurs tâches.
     *
     * @param  Collection<int, array{subject: ProjectTask, by_month: array<string, int>}>  $spent
     * @return array<string, array{minutes: int, items: array<int, array{number: string, title: string, minutes: int, non_billable: bool}>}>
     */
    protected function monthsOf(Collection $spent): array
    {
        return $spent
            ->flatMap(fn (array $spent): array => collect($spent['by_month'])
                ->map(fn (int $minutes, string $month): array => ['month' => $month, 'subject' => $spent['subject'], 'minutes' => $minutes])
                ->values()->all())
            ->groupBy('month')
            ->sortKeys()
            ->map(fn (Collection $spent): array => ['minutes' => (int) $spent->sum('minutes'), 'items' => $this->itemsOf($spent)])
            ->all();
    }

    /**
     * Sous une ligne de `BY_PROJECT`, ses tickets de TMA, tous mois confondus : leur temps, et chacun avec le sien ; null
     * sans ticket.
     *
     * @param  Collection<int, array{subject: Ticket, by_month: array<string, int>}>  $spent
     * @return array{minutes: int, items: array<int, array{number: string, title: string, minutes: int, non_billable: bool}>}|null
     */
    protected function tmaOf(Collection $spent): ?array
    {
        if ($spent->isEmpty()) {
            return null;
        }

        $tickets = $spent->map(fn (array $spent): array => ['subject' => $spent['subject'], 'minutes' => (int) array_sum($spent['by_month'])]);

        return ['minutes' => (int) $tickets->sum('minutes'), 'items' => $this->itemsOf($tickets)];
    }

    /**
     * Le temps passé ce mois-là sur chaque ticket ou tâche (pas ceux supprimés) : dans le maître, la somme des saisies ;
     * chez le client, les totaux reçus.
     *
     * @param  class-string<Ticket|ProjectTask>  $model
     * @return Collection<int, array{subject: Trackable, minutes: int}>
     */
    protected function spent(string $model, array $with = []): Collection
    {
        if (! Tma::isMaster()) {
            return $model::query()->with($with)->whereNotNull('time_by_month')->get()
                ->map(fn (Trackable $subject): array => ['subject' => $subject, 'minutes' => (int) (((array) $subject->time_by_month)[$this->month()] ?? 0)])
                ->filter(fn (array $spent): bool => $spent['minutes'] > 0)
                ->values();
        }

        $minutes = TimeEntry::query()
            ->where('subject_type', (new $model)->getMorphClass())
            ->whereBetween('worked_on', $this->monthBounds())
            ->get(['subject_id', 'minutes'])
            ->groupBy('subject_id')
            ->map(fn (Collection $entries): int => (int) $entries->sum('minutes'));

        return $model::query()->with($with)->whereKey($minutes->keys()->all())->get()
            ->map(fn (Trackable $subject): array => ['subject' => $subject, 'minutes' => $minutes[$subject->getKey()]])
            ->filter(fn (array $spent): bool => $spent['minutes'] > 0)
            ->values();
    }

    /**
     * @param  Collection<int, array{subject: Trackable, minutes: int}>  $spent
     * @return array<int, array{number: string, title: string, minutes: int, non_billable: bool}>
     */
    protected function itemsOf(Collection $spent): array
    {
        return $spent->sortByDesc('minutes')
            ->map(fn (array $item): array => [
                'number' => $item['subject']->number,
                'title' => $item['subject']->title,
                'minutes' => $item['minutes'],
                'non_billable' => $item['subject']->isNonBillable(),
            ])
            ->values()->all();
    }

    /**
     * Sous une ligne, en petit : ses tickets ou ses tâches et leur temps, « et N autres » au-delà de `ITEMS` (un clic
     * montre les autres, `expandable()`) ; par projet, ses mois (`months()`).
     */
    protected function items(array $record): HtmlString
    {
        if ($this->byProject()) {
            return $this->months($record);
        }

        $lines = collect($record['items'])->map(fn (array $item): string => e($item['number'].' '.Str::limit($item['title'], 40)).' · <strong>'.e(Duration::format($item['minutes'], self::ITEM_UNIT)).'</strong>'
            .($item['non_billable'] ? ' · '.NonBillable::mark(__('filament-tma::common.not_billable_inline')) : ''));

        return new HtmlString($this->expandable($lines, '<br>'));
    }

    /**
     * Sous une ligne de `BY_PROJECT` : ses tickets de TMA d'abord, tous mois confondus, « TMA (DES-0012 Export,
     * DES-0015 Relance) · 3 h » ; puis une ligne par mois, du plus ancien au plus récent : « Octobre 2026 (T-0001
     * Maquettes, T-0002 Export) · 5 h, dont 2 h non facturable ». Le début du titre seulement (en entier au survol, avec
     * son temps), suivi de « non facturable » pour qui a l'option ; « et N autres » au-delà de `ITEMS` (un clic montre les autres, `expandable()`). Au-delà de `MONTHS` mois, les plus
     * anciens sont réunis sous les tickets : « 3 mois plus tôt · 2 j ».
     */
    protected function months(array $record): HtmlString
    {
        $months = collect($record['months']);
        $earlier = $months->slice(0, max(0, $months->count() - self::MONTHS));

        $lines = $months->slice($earlier->count())->map(fn (array $spent, string $month): string => $this->line(static::monthName($month), $spent));

        if ($earlier->isNotEmpty()) {
            $lines->prepend(e(trans_choice('filament-tma::widgets.time_report.earlier_months', $earlier->count(), ['n' => $earlier->count()]))
                .' · '.$this->time((int) $earlier->sum('minutes'), $earlier->flatMap(fn (array $spent): array => $spent['items'])->values()->all()));
        }

        if (($record['tma'] ?? null) !== null) {
            $lines->prepend($this->line(__('filament-tma::widgets.time_report.tma'), $record['tma']));
        }

        return new HtmlString($lines->implode('<br>'));
    }

    /**
     * Une ligne sous un projet : « Octobre 2026 (T-0001 Maquettes, T-0002 Export) · 5 h », ou « TMA (…) · 3 h ».
     *
     * @param  array{minutes: int, items: array<int, array{number: string, title: string, minutes: int, non_billable: bool}>}  $spent
     */
    protected function line(string $label, array $spent): string
    {
        $names = collect($spent['items'])
            ->map(fn (array $item): string => '<span title="'.e($item['number'].' '.$item['title'].' · '.Duration::format($item['minutes'], self::ITEM_UNIT)).'">'.e($item['number'].' '.Str::limit($item['title'], self::TITLE_START, '…')).'</span>'
                .($item['non_billable'] ? ' '.NonBillable::mark(__('filament-tma::common.not_billable_inline')) : ''));

        return e($label).' ('.$this->expandable($names, ', ').') · '.$this->time($spent['minutes'], $spent['items']);
    }

    /** Le temps d'une ligne sous un projet, en gras, et sa part non facturable : « 5 h, dont 2 h non facturable ». */
    protected function time(int $minutes, array $items): string
    {
        $share = NonBillable::share(static::nonBillable($items), $minutes, self::ITEM_UNIT);

        return '<strong>'.e(Duration::format($minutes, self::ITEM_UNIT)).'</strong>'.($share !== null ? ', '.NonBillable::mark($share) : '');
    }

    /**
     * Les `ITEMS` premiers morceaux (déjà en HTML), séparés par `$glue`, puis « et N autres » : un clic montre les autres
     * à la suite, « Masquer » les replie (Alpine, sans appel au serveur). Le clic ne suit pas le lien de la ligne
     * (`recordUrl`), qui l'entoure.
     *
     * @param  Collection<int, string>  $parts
     */
    protected function expandable(Collection $parts, string $glue): string
    {
        if ($parts->count() <= self::ITEMS) {
            return $parts->implode($glue);
        }

        $others = $parts->count() - self::ITEMS;
        $toggle = fn (string $label, string $open): string => '<button type="button" class="fi-link fi-color fi-size-sm"'
            .' style="--text: var(--primary-600); --dark-text: var(--primary-400);"'
            .' x-on:click.prevent.stop="open = '.$open.'">'.e($label).'</button>';

        return '<span x-data="{ open: false }">'
            .$parts->take(self::ITEMS)->implode($glue)
            .'<span x-show="open" x-cloak>'.$glue.$parts->slice(self::ITEMS)->implode($glue).'</span>'
            .$glue
            .'<span x-show="! open">'.$toggle(trans_choice('filament-tma::common.and_others', $others, ['n' => $others]), 'true').'</span>'
            .'<span x-show="open" x-cloak>'.$toggle(__('filament-tma::widgets.time_report.show_less'), 'false').'</span>'
            .'</span>';
    }

    /** Du temps a été passé avant le mois montré : on peut y revenir. */
    protected function hasMonthBefore(): bool
    {
        if (Tma::isMaster()) {
            return TimeEntry::query()->where('worked_on', '<', $this->monthBounds()[0])->exists();
        }

        return collect([Ticket::class, ProjectTask::class])
            ->flatMap(fn (string $model): Collection => $model::query()->whereNotNull('time_by_month')->pluck('time_by_month'))
            ->flatMap(fn (?array $months): array => array_keys(array_filter($months ?? [])))
            ->contains(fn (string $month): bool => $month < $this->month());
    }

    /** Le mois montré, s'il est valide (la propriété vient du navigateur), sinon le mois en cours. */
    protected function month(): string
    {
        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $this->month) && $this->month <= static::currentMonth() ? $this->month : static::currentMonth();
    }

    protected function shiftMonth(int $months): string
    {
        return Carbon::createFromFormat('!Y-m', $this->month())->addMonthsNoOverflow($months)->format('Y-m');
    }

    /** @return array{0: string, 1: string} le premier et le dernier jour du mois montré */
    protected function monthBounds(): array
    {
        $start = Carbon::createFromFormat('!Y-m', $this->month());

        return [$start->toDateString(), $start->copy()->endOfMonth()->toDateString()];
    }

    /** Le mois montré : « Octobre 2026 ». */
    protected function monthLabel(): string
    {
        return static::monthName($this->month());
    }

    /** « Octobre 2026 », pour « 2026-10 ». */
    protected static function monthName(string $month): string
    {
        return ucfirst(Carbon::createFromFormat('!Y-m', $month)->locale(app()->getLocale())->translatedFormat('F Y'));
    }

    /** Le mois en cours, à l'heure de la personne. */
    protected static function currentMonth(): string
    {
        return now(Dates::timezone(auth()->user()))->format('Y-m');
    }
}
