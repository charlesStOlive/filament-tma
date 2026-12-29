<?php

namespace CharlesStOlive\FilamentTma\Listeners;

use CharlesStOlive\FilamentTma\Events\EntryAdded;
use CharlesStOlive\FilamentTma\Events\EntryChanged;
use CharlesStOlive\FilamentTma\Events\SnapshotMirrored;
use CharlesStOlive\FilamentTma\Events\TaskTransitioned;
use CharlesStOlive\FilamentTma\Events\TaskUpdated;
use CharlesStOlive\FilamentTma\Events\TicketTransitioned;
use CharlesStOlive\FilamentTma\Events\TimeEntryChanged;
use CharlesStOlive\FilamentTma\Models\ProjectTask;
use CharlesStOlive\FilamentTma\Support\HostedClients;
use CharlesStOlive\FilamentTma\Support\Notifier;
use CharlesStOlive\FilamentTma\Sync\TimeTotals;
use Illuminate\Support\Str;

/**
 * Prévient les utilisateurs d'ici (`Support\Notifier`) : d'un passage ou d'une entrée faits ici, ou reçus dans le
 * maître par son API ; de ce qu'apporte l'état recopié de l'autre application.
 */
class NotifyFollowers
{
    public function handle(TicketTransitioned|TaskTransitioned|EntryAdded|SnapshotMirrored|EntryChanged|TaskUpdated|TimeEntryChanged $event): void
    {
        match (true) {
            $event instanceof TicketTransitioned => Notifier::transition($event->ticket, $event->transition),
            $event instanceof TaskTransitioned => Notifier::transition($event->task, $event->transition),
            $event instanceof EntryAdded => Notifier::entry($event->entry),
            $event instanceof SnapshotMirrored => Notifier::received($event->subject, $event->transitions, $event->entries),
            default => $this->tellHostedClient($event),
        };
    }

    /** Ce qu'une application cliente découvre en recopiant l'état du maître, un client hébergé l'apprend d'ici. */
    private function tellHostedClient(EntryChanged|TaskUpdated|TimeEntryChanged $event): void
    {
        $task = $event instanceof TaskUpdated ? $event->task : $event->entry->subject;

        if (! $task instanceof ProjectTask || ! $task->isShared() || ! HostedClients::isHosted($task->clientInstanceUid())) {
            return;
        }

        if ($event instanceof EntryChanged) {
            if ($event->change === EntryChanged::WITHDRAWN) {
                Notifier::questionWithdrawn($event->entry);
            }

            return;
        }

        if ($event instanceof TaskUpdated) {
            Notifier::taskChanged($task, $event->fields, key: (string) Str::ulid());

            return;
        }

        $time = $event->entry;

        // Du temps saisi avec un message : le message le dit déjà.
        if ($event->action === 'created' && $time->entry !== null && ! $time->entry->private && $time->entry->created_at?->gt(now()->subMinute())) {
            return;
        }

        $total = TimeTotals::for($task)['total_minutes'];
        $before = match ($event->action) {
            'created' => $total - $time->minutes,
            'deleted' => $total + $time->minutes,
            default => $total - $time->minutes + (int) $time->getOriginal('minutes'),
        };

        Notifier::taskChanged($task, [], $before, key: (string) Str::ulid());
    }
}
