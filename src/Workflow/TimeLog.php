<?php

namespace CharlesStOlive\FilamentTma\Workflow;

use CharlesStOlive\FilamentTma\Contracts\Trackable;
use CharlesStOlive\FilamentTma\Enums\EntryType;
use CharlesStOlive\FilamentTma\Events\TaskUpdated;
use CharlesStOlive\FilamentTma\Events\TicketUpdated;
use CharlesStOlive\FilamentTma\Models\Entry;
use CharlesStOlive\FilamentTma\Models\ProjectTask;
use CharlesStOlive\FilamentTma\Models\Ticket;
use CharlesStOlive\FilamentTma\Models\TimeEntry;
use CharlesStOlive\FilamentTma\Support\Tma;
use CharlesStOlive\FilamentTma\Support\TmaGate;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Saisir du temps sur un ticket (maître seulement, addendum §5), avec le droit `tma.ticket.time`. Le temps se
 * saisit aussi sur un ticket terminé : on y reporte souvent une intervention après coup.
 *
 * Une saisie ne dit pas elle-même ce qui a été fait : elle porte sur un message ou une note de la fiche, ou sur la
 * fiche entière ; sur une tâche projet, aussi sur un message écrit avec elle (`addWithMessage()`). Elle ne dit pas non
 * plus si elle est facturable : l'option « Non facturable » de la fiche décide pour tout son temps
 * (`setNonBillable()`), quel que soit l'état de la fiche.
 */
final class TimeLog
{
    public function canLog(Trackable $ticket, Context $context): bool
    {
        return Tma::isMaster() && $context->fromMaster
            && $ticket->isHandledHere()
            && ($context->isSystem() || TmaGate::allows($context->user, TmaGate::TIME, $ticket));
    }

    /** @param  Entry|null  $entry  le message ou la note sur lequel porte ce temps (de la même fiche) */
    public function add(Trackable $ticket, int $minutes, \DateTimeInterface|string|null $workedOn, Context $context, ?Entry $entry = null): TimeEntry
    {
        $this->assertCanAdd($ticket, $minutes, $context);
        self::assertEntryOf($ticket, $entry);

        $time = $ticket->timeEntries()->create([
            'actor_id' => $context->actor?->getKey() ?? throw new \LogicException('Une saisie de temps a toujours un intervenant.'),
            'worked_on' => $workedOn !== null ? Carbon::parse($workedOn)->toDateString() : now()->toDateString(),
            'minutes' => $minutes,
            'origin' => $context->origin,
            'entry_id' => $entry?->getKey(),
        ]);

        $ticket->touchActivity();

        return $time;
    }

    /**
     * Le temps et le message qui dit ce qui a été fait (ou une note, avec `$type`), écrit dans l'historique de la
     * fiche : le temps porte dessus. Ensemble, ou pas du tout ; tout est vérifié avant d'écrire.
     */
    public function addWithMessage(Trackable $ticket, int $minutes, \DateTimeInterface|string|null $workedOn, string $body, Context $context, EntryType $type = EntryType::Comment): TimeEntry
    {
        $this->assertCanAdd($ticket, $minutes, $context);

        // Sur un ticket, un message va avec un passage : le temps n'y a pas de texte (addendum §3.2).
        if ($ticket instanceof Ticket) {
            throw ValidationException::withMessages(['message' => __('filament-tma::time.errors.ticket_time_needs_target')]);
        }

        if (! app(Timeline::class)->canAdd($ticket, $type, $context)) {
            throw new AuthorizationException($type === EntryType::Note
                ? __('filament-tma::time.errors.cannot_write_note')
                : __('filament-tma::time.errors.ticket_closed_for_messages'));
        }

        return DB::transaction(fn (): TimeEntry => $this->add(
            $ticket, $minutes, $workedOn, $context,
            app(Timeline::class)->add($ticket, $type, $body, $context),
        ));
    }

    /** Qui saisit du temps dit aussi s'il est facturable ; plus une fois du temps de la fiche sur une facture. */
    public function canSetNonBillable(Trackable $subject, Context $context): bool
    {
        return $this->canLog($subject, $context) && ! $subject->hasInvoicedTime();
    }

    /**
     * L'option « Non facturable » d'un ticket ou d'une tâche : tout son temps, déjà saisi ou à venir. Dans le maître,
     * quel que soit l'état de la fiche ; le client reçoit la mention (`Listeners\QueuePush`).
     */
    public function setNonBillable(Trackable $subject, bool $nonBillable, Context $context): void
    {
        if (! $this->canLog($subject, $context)) {
            throw new AuthorizationException(__('filament-tma::common.cannot_log_time'));
        }

        if ($subject->isNonBillable() === $nonBillable) {
            return;
        }

        if ($subject->hasInvoicedTime()) {
            throw ValidationException::withMessages(['non_billable' => __('filament-tma::time.errors.invoiced_no_option')]);
        }

        $subject->forceFill(['non_billable' => $nonBillable])->save();

        event($subject instanceof ProjectTask ? new TaskUpdated($subject, $context) : new TicketUpdated($subject));
    }

    private function assertCanAdd(Trackable $ticket, int $minutes, Context $context): void
    {
        if (! $this->canLog($ticket, $context)) {
            throw new AuthorizationException(__('filament-tma::common.cannot_log_time'));
        }

        if ($minutes <= 0 || $minutes > 24 * 60) {
            throw ValidationException::withMessages(['minutes' => __('filament-tma::time.errors.range')]);
        }
    }

    /** Un temps porte sur un message ou une note de la même fiche. */
    public static function assertEntryOf(Trackable $subject, ?Entry $entry): void
    {
        if ($entry === null || ($entry->subject_type === $subject->getMorphClass() && (int) $entry->subject_id === (int) $subject->getKey())) {
            return;
        }

        throw ValidationException::withMessages(['entry_id' => __('filament-tma::time.errors.message_not_on_record')]);
    }
}
