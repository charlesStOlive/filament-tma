<?php

namespace CharlesStOlive\FilamentTma\Support;

use CharlesStOlive\FilamentTma\Filament\Resources\Tasks\TaskResource;
use CharlesStOlive\FilamentTma\Models\Actor;
use CharlesStOlive\FilamentTma\Models\Entry;
use CharlesStOlive\FilamentTma\Models\ProjectTask;
use CharlesStOlive\FilamentTma\Models\Ticket;
use CharlesStOlive\FilamentTma\Workflow\Questions;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Ce qui attend un utilisateur, pour le récapitulatif quotidien (CDC §12.1) :
 *
 * - `answer` : ses demandes qui attendent sa réponse ou sa validation ;
 * - `take` : les tickets soumis à cette application, que personne n'a pris et qu'il peut prendre ;
 * - `mine` : ce qu'il traite (tickets en cours, tâches projet en cours qui lui sont confiées) ;
 * - `resume` : ses pauses qui reprennent aujourd'hui ;
 * - `questions` : les questions du Support qu'on lui pose sur des tâches projet (application cliente,
 *   `Workflow\Questions`), chacune avec son texte.
 *
 * Une attente plus longue que `notifications.digest.late_after_days` jours est signalée en retard ; une demande qui
 * attend son demandeur dit quand elle sera close sans réponse (`closes_on`).
 */
final class Digest
{
    /** @return array<string, Collection<int, array{ref: string, title: string, state: string, since: ?\DateTimeInterface, late: bool, url: ?string, closes_on: ?\DateTimeInterface, lines?: array<int, array{line: string, excerpt: ?string}>}>> */
    public static function for(Authenticatable $user): array
    {
        $actor = Actor::query()->where('instance_uid', Viewpoint::instanceUid($user))->where('remote_id', (string) $user->getAuthIdentifier())->first();
        $lateAfter = (int) config('filament-tma.notifications.digest.late_after_days', 5);

        $row = fn (Ticket|ProjectTask $item, ?\DateTimeInterface $since): array => [
            'ref' => $item->number,
            'title' => $item->title,
            'state' => $item->state->getLabel(),
            'since' => $since,
            'late' => $since !== null && now()->diffInDays($since, true) > $lateAfter
                || ($item instanceof ProjectTask && $item->due_on?->isPast()),
            'url' => rescue(fn () => $item instanceof Ticket ? TicketUrl::view($item) : null, null, false),
            'closes_on' => $item instanceof Ticket ? self::closesOn($item) : null,
        ];

        // Ses demandes quand c'est son tour.
        $answer = $actor === null ? collect() : Ticket::query()->awaiting($user)
            ->whereIn('state', ['awaiting_requester', 'pending_validation'])
            ->get()
            ->map(fn (Ticket $t) => $row($t, $t->waiting_since ?? $t->validation_requested_at ?? $t->last_activity_at));

        $take = Ticket::query()->where('state', 'submitted')->whereNull('assignee_actor_id')->get()
            ->filter(fn (Ticket $t): bool => $t->isHandledHere() && Addressables::isSupportMember($user))
            ->map(fn (Ticket $t) => $row($t, $t->submitted_at));

        $mine = $actor === null ? collect() : Ticket::query()
            ->where('assignee_actor_id', $actor->getKey())
            ->whereIn('state', ['submitted', 'in_progress'])
            ->get()
            ->filter(fn (Ticket $t): bool => $t->isHandledHere())
            ->map(fn (Ticket $t) => $row($t, $t->last_activity_at))
            ->concat(Viewpoint::isSupport($user) ? ProjectTask::query()->where('assignee_actor_id', $actor->getKey())->where('state', 'in_progress')->get()
                ->map(fn (ProjectTask $t) => $row($t, $t->published_at)) : collect());

        $resume = $actor === null ? collect() : Ticket::query()
            ->where('assignee_actor_id', $actor->getKey())
            ->where('state', 'paused')
            ->whereDate('paused_until', now()->toDateString())
            ->get()
            ->map(fn (Ticket $t) => $row($t, $t->paused_until));

        $questions = Questions::openFor($user)->map(fn (Entry $question): array => [
            'ref' => $question->subject->number,
            'title' => $question->subject->title,
            'state' => __('filament-tma::common.support_question'),
            'since' => $question->created_at,
            'late' => now()->diffInDays($question->created_at, true) > $lateAfter,
            'url' => rescue(fn (): string => TaskResource::getUrl('view', ['record' => $question->subject], panel: Filament::getCurrentOrDefaultPanel()?->getId()).'#tma-entry-'.$question->getKey(), null, false),
            'closes_on' => null,
            'lines' => [[
                'line' => __('filament-tma::notifications.digest.asks', ['who' => $question->author === null ? __('filament-tma::notifications.the_support')
                    : $question->author->name.(($team = $question->author->team()) !== null ? " ({$team})" : '')]),
                'excerpt' => Str::limit(Str::squish(Html::toText($question->body)), 300),
            ]],
        ]);

        return array_filter(compact('answer', 'take', 'mine', 'resume', 'questions'), fn (Collection $items): bool => $items->isNotEmpty());
    }

    /** Quand une demande qui attend son demandeur sera close sans réponse (`auto_close`), sinon null. */
    private static function closesOn(Ticket $ticket): ?\DateTimeInterface
    {
        if (! config('filament-tma.auto_close.enabled', true) || ! in_array($ticket->state::getMorphClass(), ['awaiting_requester', 'pending_validation'], true) || $ticket->last_activity_at === null) {
            return null;
        }

        $closesOn = $ticket->last_activity_at->copy()->addDays((int) config('filament-tma.auto_close.after_days', 28));

        return $ticket->auto_close_warned_at !== null
            ? max($closesOn, $ticket->auto_close_warned_at->copy()->addDays((int) config('filament-tma.auto_close.warn_days_before', 7)))
            : $closesOn;
    }
}
