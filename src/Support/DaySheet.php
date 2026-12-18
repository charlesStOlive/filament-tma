<?php

namespace CharlesStOlive\FilamentTma\Support;

use Carbon\CarbonImmutable;
use CharlesStOlive\FilamentTma\Models\ProjectTask;
use CharlesStOlive\FilamentTma\Models\Ticket;
use CharlesStOlive\FilamentTma\Models\TimeEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Une journée de travail chez le Support (la page « Ma journée », maître seulement) : les tickets et les tâches projet
 * ouverts ce jour-là, que ce soit le tour du Support ou non, et ceux qui ont été clos, annulés ou terminés ce jour-là ;
 * plus, quel que soit leur état, ceux où la personne a saisi du temps ce jour-là. Pour chacun, son temps du jour (celui
 * de la personne) et son temps total (de tous) ; en bas, le temps de la personne ce jour-là et dans le mois.
 *
 * Ouvert un jour donné : arrivé chez le Support (créé) au plus tard ce jour-là, et pas encore terminé au début du jour.
 * Une tâche compte aussi dès son début (`starts_on`) : créée après coup, elle se trouve aux jours où elle a commencé.
 * Un brouillon du Support compte : c'est du travail en cours. Les jours se lisent dans le fuseau de la personne.
 */
final class DaySheet
{
    /** Les états qui terminent un ticket, une tâche. */
    private const TICKET_ENDS = ['closed', 'cancelled'];

    private const TASK_ENDS = ['done', 'cancelled'];

    /**
     * @param  CarbonImmutable  $day  le jour (sa date seule compte)
     * @param  array<int, int>  $actorIds  la personne (`Actor::idsFor()`) : son temps
     * @param  array<int, string>  $instances  les applications clientes retenues ; vide, toutes
     * @param  string  $timezone  le fuseau de la personne, où se lit le jour
     */
    public function __construct(
        public readonly CarbonImmutable $day,
        private readonly array $actorIds,
        private readonly array $instances = [],
        private readonly string $timezone = 'UTC',
    ) {}

    /**
     * Les tickets puis les tâches du jour, chacun avec son temps du jour (`day`, celui de la personne) et son temps total
     * (`total`, de tous).
     *
     * @return Collection<int, array{subject: Ticket|ProjectTask, day: int, total: int}>
     */
    public function items(): Collection
    {
        $dayTimes = $this->myTime()
            ->where('worked_on', $this->day->toDateString())
            ->groupBy('subject_type', 'subject_id')
            ->selectRaw('subject_type, subject_id, SUM(minutes) AS minutes')
            ->get()
            ->mapWithKeys(fn (TimeEntry $row): array => [$row->subject_type.'#'.$row->subject_id => (int) $row->getAttribute('minutes')]);

        $withTime = fn (Model $model): array => $dayTimes->keys()
            ->filter(fn (string $key): bool => str_starts_with($key, $model->getMorphClass().'#'))
            ->map(fn (string $key): int => (int) substr($key, strrpos($key, '#') + 1))
            ->values()
            ->all();

        $tickets = $this->openOnDay(Ticket::query(), 'source_instance_uid', self::TICKET_ENDS, ['closed_at', 'cancelled_at'], $withTime(new Ticket))
            ->with(['project', 'requester', 'assignee'])
            ->get();

        $tasks = $this->openOnDay(ProjectTask::query(), 'target_instance_uid', self::TASK_ENDS, ['done_at', 'cancelled_at'], $withTime(new ProjectTask), 'starts_on')
            ->with('project')
            ->get();

        return $tickets->toBase()->merge($tasks)->map(fn (Ticket|ProjectTask $subject): array => [
            'subject' => $subject,
            'day' => $dayTimes[$subject->getMorphClass().'#'.$subject->getKey()] ?? 0,
            'total' => (int) $subject->getAttribute('time_total_minutes'),
        ]);
    }

    /** Le temps de la personne ce jour-là, dans les applications retenues ; avec `$nonBillable`, le non facturable seul. */
    public function dayMinutes(bool $nonBillable = false): int
    {
        return (int) $this->counted($nonBillable)->where('worked_on', $this->day->toDateString())->sum('minutes');
    }

    /** Le temps de la personne dans le mois du jour, de même. */
    public function monthMinutes(bool $nonBillable = false): int
    {
        return (int) $this->counted($nonBillable)
            ->whereBetween('worked_on', [$this->day->startOfMonth()->toDateString(), $this->day->endOfMonth()->toDateString()])
            ->sum('minutes');
    }

    /**
     * Les tickets ou les tâches ouverts ce jour-là, ou finis ce jour-là, ou dont `$ids` (du temps ce jour-là), avec leur
     * temps total.
     *
     * @param  array<int, string>  $ends  les états finaux
     * @param  array<int, string>  $endedAt  les colonnes qui datent la fin
     * @param  array<int, int>  $ids
     * @param  string|null  $startsOn  la colonne du début saisi, s'il y en a une : il compte quand il précède la création
     */
    private function openOnDay(Builder $query, string $instanceColumn, array $ends, array $endedAt, array $ids, ?string $startsOn = null): Builder
    {
        [$start, $end] = $this->bounds();

        return $query
            ->when($this->instances !== [], fn (Builder $q): Builder => $q->whereIn($instanceColumn, $this->instances))
            ->where(fn (Builder $q): Builder => $q
                ->where(fn (Builder $q): Builder => $q
                    ->where(fn (Builder $q): Builder => $q
                        ->where('created_at', '<=', $end)
                        ->when($startsOn !== null, fn (Builder $q): Builder => $q->orWhere($startsOn, '<=', $this->day->toDateString())))
                    ->where(function (Builder $q) use ($ends, $endedAt, $start): void {
                        $q->whereNotIn('state', $ends);

                        foreach ($endedAt as $column) {
                            $q->orWhere($column, '>=', $start);
                        }
                    }))
                ->when($ids !== [], fn (Builder $q): Builder => $q->orWhereIn($q->getModel()->getQualifiedKeyName(), $ids)))
            ->withSum('timeEntries as time_total_minutes', 'minutes');
    }

    /** Les saisies de la personne. */
    private function myTime(): Builder
    {
        return TimeEntry::query()->whereIn('actor_id', $this->actorIds);
    }

    /** Les saisies comptées dans les sommes ; `$nonBillable` : celles d'une fiche qui a l'option (même supprimée). */
    private function counted(bool $nonBillable): Builder
    {
        return $this->inInstances($this->myTime())
            ->when($nonBillable, fn (Builder $q): Builder => $q->whereHasMorph('subject', [Ticket::class, ProjectTask::class],
                fn (Builder $q): Builder => $q->withTrashed()->where('non_billable', true)));
    }

    /** Les saisies sur un ticket ou une tâche des applications retenues. */
    private function inInstances(Builder $query): Builder
    {
        return $query->when($this->instances !== [], fn (Builder $q): Builder => $q->whereHasMorph('subject', [Ticket::class, ProjectTask::class],
            fn (Builder $q, string $type): Builder => $q->whereIn($type === Ticket::class ? 'source_instance_uid' : 'target_instance_uid', $this->instances)));
    }

    /**
     * Le début et la fin du jour, dans le fuseau de la personne, ramenés à celui de l'application (celui des dates
     * enregistrées).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function bounds(): array
    {
        $local = CarbonImmutable::parse($this->day->toDateString(), $this->timezone);

        return [
            $local->startOfDay()->setTimezone(config('app.timezone')),
            $local->endOfDay()->setTimezone(config('app.timezone')),
        ];
    }
}
