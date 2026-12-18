<?php

namespace CharlesStOlive\FilamentTma\Support;

use Carbon\CarbonImmutable;
use CharlesStOlive\FilamentTma\Models\ProjectTask;
use CharlesStOlive\FilamentTma\Models\Ticket;
use CharlesStOlive\FilamentTma\States\Task\TaskState;
use CharlesStOlive\FilamentTma\States\Ticket\TicketState;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Les filtres de « Ma journée » : ce qu'on garde des tickets et des tâches, dans la liste comme dans les sommes du bas
 * (`DaySheet`). Un filtre vide garde tout.
 *
 * Un filtre d'état ne touche que les siens : celui des tickets laisse les tâches, et l'inverse. L'application, la date de
 * création et celle de la dernière activité valent pour les deux. Les dates vont du premier jour au dernier compris,
 * l'une ou l'autre seule aussi, dans le fuseau de la personne.
 */
final readonly class DayFilters
{
    /**
     * @param  array<int, string>  $instances  les applications clientes (`uid`)
     * @param  array<int, string>  $ticketStates
     * @param  array<int, string>  $taskStates
     */
    public function __construct(
        public array $instances = [],
        public array $ticketStates = [],
        public array $taskStates = [],
        public ?string $createdFrom = null,
        public ?string $createdUntil = null,
        public ?string $activeFrom = null,
        public ?string $activeUntil = null,
    ) {}

    /** L'état des filtres de la table (`MyDay::table()`). */
    public static function fromTable(?array $filters): self
    {
        $values = fn (string $filter): array => array_values(array_filter((array) ($filters[$filter]['values'] ?? []), 'is_string'));
        $date = fn (string $filter, string $field): ?string => self::date($filters[$filter][$field] ?? null);

        return new self(
            $values('instance'),
            $values('ticket_state'),
            $values('task_state'),
            $date('created', 'from'),
            $date('created', 'until'),
            $date('activity', 'from'),
            $date('activity', 'until'),
        );
    }

    public function isEmpty(): bool
    {
        return $this == new self;
    }

    /** Les tickets, ou les tâches, que ces filtres gardent. */
    public function apply(Builder $query, string $timezone): Builder
    {
        $isTicket = $query->getModel() instanceof Ticket;
        $states = $isTicket ? $this->ticketStates : $this->taskStates;
        $created = $query->qualifyColumn('created_at');
        $active = DB::raw('COALESCE('.$query->getGrammar()->wrap($query->qualifyColumn('last_activity_at')).', '.$query->getGrammar()->wrap($created).')');

        return $query
            ->when($this->instances !== [], fn (Builder $q): Builder => $q->whereIn($isTicket ? 'source_instance_uid' : 'target_instance_uid', $this->instances))
            ->when($states !== [], fn (Builder $q): Builder => $q->whereIn($q->qualifyColumn('state'), $states))
            ->when($this->createdFrom, fn (Builder $q, string $day): Builder => $q->where($created, '>=', self::bounds($day, $timezone)[0]))
            ->when($this->createdUntil, fn (Builder $q, string $day): Builder => $q->where($created, '<=', self::bounds($day, $timezone)[1]))
            ->when($this->activeFrom, fn (Builder $q, string $day): Builder => $q->where($active, '>=', self::bounds($day, $timezone)[0]))
            ->when($this->activeUntil, fn (Builder $q, string $day): Builder => $q->where($active, '<=', self::bounds($day, $timezone)[1]));
    }

    /** @return array<string, string> les états d'un ticket : `in_progress` => « En cours » */
    public static function ticketStateOptions(): array
    {
        return TicketState::getStatesLabel(Ticket::class);
    }

    /** @return array<string, string> ceux d'une tâche */
    public static function taskStateOptions(): array
    {
        return TaskState::getStatesLabel(ProjectTask::class);
    }

    /**
     * Le début et la fin d'un jour, dans le fuseau de la personne, ramenés à celui de l'application (celui des dates
     * enregistrées).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function bounds(string $day, string $timezone): array
    {
        $local = CarbonImmutable::parse($day, $timezone);

        return [
            $local->startOfDay()->setTimezone(config('app.timezone')),
            $local->endOfDay()->setTimezone(config('app.timezone')),
        ];
    }

    /** Un jour venu du navigateur ou de la session (`Y-m-d`, avec ou sans heure) ; faux, il ne filtre pas. */
    public static function date(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $value, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            ? $m[0]
            : null;
    }
}
