<?php

namespace CharlesStOlive\FilamentTma\Support;

use CharlesStOlive\FilamentTma\Contracts\Trackable;
use CharlesStOlive\FilamentTma\Enums\NoticeEvent;
use CharlesStOlive\FilamentTma\Enums\NoticeMode;
use CharlesStOlive\FilamentTma\Enums\NoticeTone;
use CharlesStOlive\FilamentTma\Enums\RecipientRole;
use CharlesStOlive\FilamentTma\Enums\Side;
use CharlesStOlive\FilamentTma\Enums\TicketOpening;
use CharlesStOlive\FilamentTma\Models\Actor;
use CharlesStOlive\FilamentTma\Models\Entry;
use CharlesStOlive\FilamentTma\Models\Notice;
use CharlesStOlive\FilamentTma\Models\ProjectTask;
use CharlesStOlive\FilamentTma\Models\StateTransition;
use CharlesStOlive\FilamentTma\Models\Ticket;
use CharlesStOlive\FilamentTma\Notifications\NoticeNotification;
use CharlesStOlive\FilamentTma\States\Ticket\AwaitingRequester;
use CharlesStOlive\FilamentTma\States\Ticket\PendingValidation;
use CharlesStOlive\FilamentTma\States\Ticket\Submitted;
use CharlesStOlive\FilamentTma\States\Ticket\TicketState;
use CharlesStOlive\FilamentTma\Sync\TimeTotals;
use CharlesStOlive\FilamentTma\Workflow\Questions;
use CharlesStOlive\FilamentTma\Workflow\Recipients;
use CharlesStOlive\FilamentTma\Workflow\TaskWorkflow;
use CharlesStOlive\FilamentTma\Workflow\TicketWorkflow;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Qui prévenir, ici, de ce qui arrive à un ticket ou à une tâche, et comment. Un ticket engage, une tâche informe :
 *
 * - **Ticket.** Ses destinataires principaux voient tout dans la cloche. Quand le ticket attend l'un d'eux (le Support
 *   le lui ouvre, ou la main lui revient), c'est une action (`NoticeTone::Action`) : un courriel s'il a choisi l'e-mail
 *   direct, sinon son bilan du matin. Une fin de ticket (`NoticeTone::Outcome`), et les nouvelles du Support qui garde
 *   la main (« En cours », une information), vont dans la cloche et le bilan. Une
 *   relance faite à la main part toujours par courriel ; le rappel de ce qui ne bouge plus, seulement dans le bilan.
 * - **Tâche.** Chez le client, la cloche et le bilan de la semaine, jamais de courriel, sauf « Informer par courriel »
 *   (un message marqué `meta.notify`). Une question du Support (`Workflow\Questions`) engage, elle : à qui elle est
 *   posée, comme un ticket qui l'attend. Dans le maître, le Support n'apprend que ce que le client écrit sur une tâche,
 *   comme une action.
 * - Un secondaire ne l'apprend que dans son bilan (« En copie ») ; les autres, rien.
 *
 * Chaque application prévient ses propres utilisateurs (addendum §4) : ce qui est fait ici passe par les événements du
 * workflow (`Listeners\NotifyFollowers`), ce qui arrive de l'autre application par l'état recopié
 * (`Events\SnapshotMirrored`, `Sync\Mirror`). Une même chose n'est dite qu'une fois à une personne (`Notice::$key`), et
 * jamais à son auteur.
 *
 * Un client hébergé (docs/ESPACE-EXT.md) a ses personnes ici, avec le Support : chacun est alors prévenu comme il le
 * serait dans son application, et avec ses mots (`each()`).
 */
final class Notifier
{
    /** Les passages qui terminent un ticket. */
    private const OUTCOMES = ['validate', 'refuse', 'cancel', 'force-close', 'auto-close'];

    /**
     * Les nouvelles du Support qui garde la main (« En cours ») : personne n'est attendu, chacun l'apprend dans la
     * cloche et le bilan du matin.
     */
    private const UPDATES = ['progress'];

    /** Les noms des champs d'une tâche, pour dire ce qui a changé. */
    private const TASK_FIELDS = ['title', 'description', 'starts_on', 'due_on', 'project_id'];

    private static bool $muted = false;

    /** Fait le travail sans prévenir personne (les exemples de `tma:demo`). */
    public static function muted(\Closure $callback): mixed
    {
        $previous = self::$muted;
        self::$muted = true;

        try {
            return $callback();
        } finally {
            self::$muted = $previous;
        }
    }

    /**
     * Ce qui vient d'arriver de l'autre application, dans l'ordre : les passages, puis les entrées.
     *
     * @param  array<int, StateTransition>  $transitions
     * @param  array<int, Entry>  $entries
     */
    public static function received(Trackable $subject, array $transitions, array $entries): void
    {
        foreach ($transitions as $transition) {
            self::transition($subject, $transition);
        }

        foreach ($entries as $entry) {
            self::entry($entry);
        }
    }

    /** Un passage de ticket ou de tâche, fait ici ou reçu. */
    public static function transition(Trackable $subject, StateTransition $transition): void
    {
        if (self::$muted) {
            return;
        }

        if ($subject instanceof ProjectTask) {
            self::taskTransition($subject, $transition);

            return;
        }

        if (! $subject instanceof Ticket) {
            return;
        }

        $move = $transition->move;
        $side = rescue(fn (): ?Side => TicketState::make($transition->to_state, $subject)->inHandsOf(), null, false);
        $requesterSide = self::requesterSide($subject);
        // Le Support ouvre un ticket pour le client : chez le client, il attend ses destinataires.
        $opens = in_array($move, ['publish', 'auto-publish'], true) && $subject->opening !== TicketOpening::Notice;
        // Une demande qui arrive, ou un ticket ouvert pour soi : on cite ce qui est demandé.
        $excerpt = in_array($move, ['transmit', 'publish', 'auto-publish'], true)
            ? self::excerpt($subject->description)
            : self::transitionExcerpt($subject, $transition);

        foreach (self::each(app(Recipients::class)->local($subject)) as ['user' => $user, 'role' => $role]) {
            if ($transition->actor?->isUser($user)) {
                continue;
            }

            $opened = $opens && Viewpoint::isClient($user);

            $holds = match ($side) {
                Side::Requester => $requesterSide->has((string) $user->getAuthIdentifier()),
                // Sans contact, le Support tout entier est attendu.
                Side::Handler => $subject->assignee !== null
                    ? $subject->assignee->isUser($user)
                    : $subject->isHandledHere() && Addressables::isSupportMember($user),
                default => false,
            };
            $target = ($holds || $opened) && ! in_array($move, self::UPDATES, true);
            $tone = match (true) {
                $target => NoticeTone::Action,
                // Une information du Support se lit comme une fin de ticket : la cloche et le bilan.
                in_array($move, self::OUTCOMES, true), $opened === false && $subject->opening === TicketOpening::Notice && in_array($move, ['publish', 'auto-publish'], true) => NoticeTone::Outcome,
                default => NoticeTone::Info,
            };

            self::send($user, $target ? NoticeEvent::Turn : ($move === 'auto-close' ? NoticeEvent::AutoClosed : NoticeEvent::Progress), $subject, "transition:{$transition->ulid}", [
                'line' => self::moveLine($subject, $transition, $target),
                'excerpt' => $excerpt,
                ...($target ? self::expected($subject, $move, $transition->actor, $user) : []),
            ], $role, $tone, inDigest: in_array($move, self::UPDATES, true));
        }
    }

    /** Un message ou une note, écrit ici ou reçu. Le message d'un passage est dit avec le passage. */
    public static function entry(Entry $entry): void
    {
        if (self::$muted || $entry->private || $entry->trashed() || filled($entry->meta['transition'] ?? null)) {
            return;
        }

        $subject = $entry->subject;

        if ($subject instanceof ProjectTask) {
            self::taskEntry($subject, $entry);

            return;
        }

        if (! $subject instanceof Ticket) {
            return;
        }

        $author = $entry->author;
        $key = "entry:{$entry->ulid}";
        $excerpt = self::excerpt($entry->body);

        // Une relance, faite à la main : à qui a la main, toujours par courriel.
        if (! empty($entry->meta['reminder'])) {
            foreach (self::each(self::holders($subject)) as $user) {
                if (! $author?->isUser($user)) {
                    self::send($user, NoticeEvent::Reminder, $subject, $key, [
                        'line' => __('filament-tma::notifications.remind.line', ['who' => self::who($author)]),
                        'headline' => __('filament-tma::notifications.remind.title'),
                        'excerpt' => $excerpt,
                        ...self::expectedNow($subject, $user),
                    ], RecipientRole::Primary, NoticeTone::Action, forceMail: true);
                }
            }

            return;
        }

        foreach (self::each(app(Recipients::class)->local($subject)) as ['user' => $user, 'role' => $role]) {
            if (! $author?->isUser($user)) {
                self::send($user, $entry->isNote() ? NoticeEvent::Note : NoticeEvent::Message, $subject, $key, [
                    'line' => __($entry->isNote() ? 'filament-tma::notifications.entry.note' : 'filament-tma::notifications.entry.message', ['who' => self::who($author)]),
                    'excerpt' => $excerpt,
                ], $role, NoticeTone::Info);
            }
        }
    }

    /**
     * Des personnes viennent d'être nommées destinataires principaux (pas par un automatisme) : elles l'apprennent
     * dans la cloche, sauf l'auteur du changement.
     *
     * @param  array<int, int>  $actorIds
     */
    public static function recipientsAdded(Trackable $subject, array $actorIds, ?Actor $by = null): void
    {
        if (self::$muted || $actorIds === []) {
            return;
        }

        foreach (self::each(app(Recipients::class)->local($subject)) as ['user' => $user, 'actor' => $actor, 'role' => $role]) {
            // Une tâche est le travail du Support : il ne se prévient pas lui-même.
            if ($subject instanceof ProjectTask && Viewpoint::isSupport($user)) {
                continue;
            }

            // Un secondaire le voit à sa place dans le bilan (« En copie ») : inutile de le lui dire.
            if (! in_array((int) $actor->getKey(), $actorIds, true) || $by?->isUser($user) || $role === RecipientRole::Secondary) {
                continue;
            }

            $line = $by !== null ? __('filament-tma::notifications.recipient.added_by', ['who' => self::who($by)]) : __('filament-tma::notifications.recipient.added');

            self::send($user, NoticeEvent::Recipient, $subject, 'recipient:'.$subject->getMorphClass().':'.$subject->getKey().':'.$actor->getKey().':'.now()->getTimestamp(), ['line' => $line], $role, NoticeTone::Info);
        }
    }

    /**
     * Client : une tâche a changé sans passage ni message (le Support l'a modifiée, ou du temps y a été saisi), recopiée du
     * maître, ou ici pour un client hébergé (`$key` dit alors de quel changement il s'agit). Ses destinataires l'apprennent dans la cloche et le bilan de la semaine.
     *
     * @param  array<int, string>  $fields  les champs changés (`title`, `description`, `starts_on`, `due_on`, `project_id`)
     */
    public static function taskChanged(ProjectTask $task, array $fields, ?int $minutesBefore = null, ?string $key = null): void
    {
        if (self::$muted || ! self::reachesClient($task) || $task->trashed() || $task->published_at === null) {
            return;
        }

        $lines = [];

        if ($fields !== []) {
            $lines[] = __('filament-tma::notifications.task.changed', ['fields' => implode(', ', array_map(fn (string $field): string => in_array($field, self::TASK_FIELDS, true) ? __("filament-tma::notifications.task_fields.{$field}") : $field, $fields))]);
        }

        $minutes = TimeTotals::for($task)['total_minutes'];

        if ($minutesBefore !== null && $minutes !== $minutesBefore) {
            $lines[] = $minutes > $minutesBefore
                ? __('filament-tma::notifications.task.time_added', ['total' => Duration::format($minutes, Duration::AUTO), 'added' => Duration::format($minutes - $minutesBefore, Duration::AUTO)])
                : __('filament-tma::notifications.task.time_total', ['total' => Duration::format($minutes, Duration::AUTO)]);
        }

        if ($lines === []) {
            return;
        }

        foreach (self::clients($task) as ['user' => $user, 'role' => $role]) {
            self::send($user, NoticeEvent::Task, $task, 'task-changed:'.($key ?? "{$task->getKey()}:{$task->sync_version}"), ['line' => implode(' ', $lines)], $role, NoticeTone::Info);
        }
    }

    /**
     * L'avertissement de clôture automatique, au demandeur : une action, puisqu'une réponse suffit à garder le ticket
     * ouvert (un courriel s'il a choisi l'e-mail direct, sinon son bilan du matin).
     */
    public static function autoCloseWarning(Ticket $ticket, \DateTimeInterface $closesOn): void
    {
        if (self::$muted) {
            return;
        }

        foreach (self::each(self::requesterSide($ticket)) as $user) {
            $date = Dates::format($closesOn, 'd/m/Y', $user);

            self::send($user, NoticeEvent::AutoCloseWarning, $ticket, 'auto-close-warning:'.$ticket->getKey().':'.($ticket->auto_close_warned_at?->getTimestamp() ?? now()->getTimestamp()), [
                'line' => __('filament-tma::notifications.closing.line', ['date' => $date]),
                'headline' => __('filament-tma::notifications.closing.title', ['date' => $date]),
                'action' => __('filament-tma::notifications.closing.hint'),
                'closes_on' => $closesOn->format(\DateTimeInterface::ATOM),
                'button' => __('filament-tma::notifications.open_ticket'),
            ], RecipientRole::Primary, NoticeTone::Action);
        }
    }

    /**
     * Rappelle à qui a la main un ticket ou une tâche qui ne bouge plus depuis `$days` jours, dans son bilan (pas à
     * qui ne le reçoit pas), une fois par période de `notifications.stale.after_days` jours.
     *
     * @return int le nombre de personnes rappelées
     */
    public static function stale(Trackable $subject, int $days, bool $dryRun = false): int
    {
        if (self::$muted) {
            return 0;
        }

        $period = (int) config('filament-tma.notifications.stale.after_days', 7);
        $line = match (true) {
            $subject instanceof ProjectTask => __('filament-tma::notifications.stale.task', ['days' => $days]),
            $subject instanceof Ticket && $subject->state instanceof Submitted => __('filament-tma::notifications.stale.submitted', ['days' => $days]),
            default => __('filament-tma::notifications.stale.waiting', ['days' => $days]),
        };
        $sent = 0;

        foreach (self::each(self::holders($subject)) as $user) {
            $recent = Notice::query()->for($user)
                ->where('event', NoticeEvent::Stale->value)
                ->where('subject_type', $subject->getMorphClass())->where('subject_id', $subject->getKey())
                ->where('created_at', '>', now()->subDays($period))
                ->exists();

            if ($recent || ! NoticeChannels::digest($user)) {
                continue;
            }

            $sent++;

            if (! $dryRun) {
                self::send($user, NoticeEvent::Stale, $subject, 'stale:'.$subject->getMorphClass().':'.$subject->getKey().':'.now()->toDateString(), ['line' => $line],
                    RecipientRole::Primary, NoticeTone::Action, mode: NoticeMode::Grouped);
            }
        }

        return $sent;
    }

    /**
     * Qui a la main, ici : le demandeur, ou l'intervenant ; un ticket soumis que personne n'a pris, qui peut le
     * prendre ; une tâche, son intervenant.
     *
     * @return Collection<string, Authenticatable>
     */
    public static function holders(Trackable $subject): Collection
    {
        if ($subject instanceof ProjectTask) {
            return self::keyed(collect([self::localUser($subject->assignee)]));
        }

        if (! $subject instanceof Ticket || $subject->state->isFinal()) {
            return collect();
        }

        return match ($subject->sideInCharge()) {
            Side::Requester => self::requesterSide($subject),
            Side::Handler => match (true) {
                $subject->assignee !== null => self::keyed(collect([self::localUser($subject->assignee)])),
                // Dit par l'installation : c'est peut-être le client qui relance.
                $subject->state instanceof Submitted && Viewpoint::as(null, fn (): bool => $subject->isHandledHere()) => self::mayTakeCharge(),
                default => collect(),
            },
            default => collect(),
        };
    }

    /**
     * Le côté demandeur d'un ticket, ici : le demandeur (celui qui a pris la main, s'il y en a un).
     *
     * @return Collection<string, Authenticatable>
     */
    public static function requesterSide(Ticket $ticket): Collection
    {
        return self::keyed(collect([self::localUser($ticket->requester)]));
    }

    /** Client : un passage de tâche fait par le Support. Le Support, lui, n'en apprend rien : c'est lui qui les fait. */
    private static function taskTransition(ProjectTask $task, StateTransition $transition): void
    {
        if (! self::reachesClient($task)) {
            return;
        }

        $line = fn (string $who): string => match ($transition->move) {
            // La tâche est le travail du Support : le client la suit, il n'a rien à en faire.
            'publish', 'auto-publish' => $task->project_id !== null ? __('filament-tma::notifications.task.added_to_project') : __('filament-tma::notifications.task.opened'),
            'complete' => __('filament-tma::notifications.task.completed', ['who' => $who]),
            'cancel' => __('filament-tma::notifications.task.cancelled', ['who' => $who]),
            'reopen' => __('filament-tma::notifications.task.reopened', ['who' => $who]),
            default => __('filament-tma::notifications.task.moved', ['who' => $who, 'move' => rescue(fn (): string => app(TaskWorkflow::class)->move($transition->move)->labelFor($task), $transition->move, false)]),
        };

        foreach (self::clients($task) as ['user' => $user, 'role' => $role]) {
            if (! $transition->actor?->isUser($user)) {
                self::send($user, NoticeEvent::Task, $task, "transition:{$transition->ulid}", ['line' => $line(self::who($transition->actor)), 'excerpt' => self::transitionExcerpt($task, $transition)], $role, NoticeTone::Info);
            }
        }
    }

    /**
     * Un message ou une note sur une tâche. Dans le maître, seulement ce qu'écrit le client : le Support y répond s'il
     * le faut. Chez le client, pour information (cloche, bilan de la semaine), sauf « Informer par courriel ».
     */
    private static function taskEntry(ProjectTask $task, Entry $entry): void
    {
        $author = $entry->author;
        $key = "entry:{$entry->ulid}";
        $excerpt = self::excerpt($entry->body);

        if (Tma::isMaster() && $author !== null && ! $author->isLocal()) {
            $answers = ! $entry->isNote() && $entry->parent?->isQuestion();

            foreach (self::each(app(Recipients::class)->local($task)) as ['user' => $user, 'role' => $role]) {
                if (! Viewpoint::isSupport($user)) {
                    continue;
                }

                $who = self::who($author);
                self::send($user, $entry->isNote() ? NoticeEvent::Note : NoticeEvent::Message, $task, $key, [
                    'line' => match (true) {
                        $entry->isNote() => __('filament-tma::notifications.task.note', ['who' => $who]),
                        $answers => __('filament-tma::notifications.task.answered_question', ['who' => $who]),
                        default => __('filament-tma::notifications.task.commented', ['who' => $who]),
                    },
                    'headline' => $answers
                        ? __('filament-tma::notifications.task.answered_title', ['who' => self::who($author, short: true)])
                        : __('filament-tma::notifications.task.commented_title', ['who' => self::who($author, short: true)]),
                    'excerpt' => $excerpt,
                    'action' => __('filament-tma::notifications.task.reply_hint'),
                    'button' => __('filament-tma::notifications.open_task'),
                ], $role, NoticeTone::Action);
            }
        }

        if (! self::reachesClient($task)) {
            return;
        }

        if ($entry->isQuestion()) {
            self::question($task, $entry);

            return;
        }

        $informed = ! empty($entry->meta['notify']);
        $line = fn (string $who): string => match (true) {
            $informed => __('filament-tma::notifications.task.informs', ['who' => $who]),
            $entry->isNote() => __('filament-tma::notifications.entry.note', ['who' => $who]),
            $entry->parent?->isQuestion() && $author?->instance_uid === $task->clientInstanceUid() => __('filament-tma::notifications.task.answered_question', ['who' => $who]),
            $entry->parent?->isQuestion() => __('filament-tma::notifications.task.question_message', ['who' => $who]),
            default => __('filament-tma::notifications.entry.message', ['who' => $who]),
        };

        foreach (self::clients($task) as ['user' => $user, 'role' => $role]) {
            if (! $author?->isUser($user)) {
                self::send($user, $entry->isNote() ? NoticeEvent::Note : NoticeEvent::Message, $task, $key, [
                    'line' => $line(self::who($author)),
                    'excerpt' => $informed ? null : $excerpt,
                    'message' => $informed ? Html::toText($entry->body) : null,
                    'headline' => $informed ? __('filament-tma::notifications.task.informs_title') : null,
                ], $role, NoticeTone::Info, forceMail: $informed && $role === RecipientRole::Primary);
            }
        }
    }

    /**
     * Client : une question du Support sur une tâche. À qui elle est posée, c'est une action, comme un ticket qui
     * l'attend (même s'il n'est qu'en copie de la tâche) ; les autres destinataires le lisent pour information.
     */
    private static function question(ProjectTask $task, Entry $question): void
    {
        $key = "entry:{$question->ulid}";
        $excerpt = self::excerpt($question->body);
        $addressees = self::keyed(Questions::addressees($question));

        foreach (self::each($addressees) as $user) {
            self::send($user, NoticeEvent::Question, $task, $key, [
                'line' => __('filament-tma::notifications.question.line', ['who' => self::who($question->author)]),
                'headline' => __('filament-tma::notifications.question.title'),
                'excerpt' => $excerpt,
                'action' => __('filament-tma::notifications.question.hint_task'),
                'button' => __('filament-tma::common.reply'),
            ], RecipientRole::Primary, NoticeTone::Action);
        }

        $names = implode(', ', Questions::names($question));

        foreach (self::clients($task) as ['user' => $user, 'role' => $role]) {
            if (! $addressees->has((string) $user->getAuthIdentifier()) && ! $question->author?->isUser($user)) {
                self::send($user, NoticeEvent::Message, $task, $key, [
                    'line' => __('filament-tma::notifications.question.asked', ['who' => self::who($question->author), 'names' => $names]),
                    'excerpt' => $excerpt,
                ], $role, NoticeTone::Info);
            }
        }
    }

    /** Client : le Support a retiré sa question ; qui devait y répondre l'apprend dans la cloche. */
    public static function questionWithdrawn(Entry $question): void
    {
        $task = $question->subject;

        if (self::$muted || ! $task instanceof ProjectTask) {
            return;
        }

        foreach (self::each(Questions::addressees($question)) as $user) {
            self::send($user, NoticeEvent::Question, $task, "question-withdrawn:{$question->ulid}", [
                'line' => __('filament-tma::notifications.question.withdrawn'),
                'excerpt' => self::excerpt($question->body),
            ], RecipientRole::Primary, NoticeTone::Info);
        }
    }

    /**
     * Écrit la notification d'une personne et l'envoie :
     *
     * - un secondaire : rien tout de suite, son bilan (du matin, ou de la semaine pour une tâche) s'il le reçoit ;
     * - un principal : la cloche toujours (si l'application l'a) ; un courriel pour une action s'il a choisi l'e-mail
     *   direct, ou quand c'est imposé (`$forceMail` : relance, « Informer par courriel ») ; une action sans courriel,
     *   une fin de ticket et ce qui arrive à une tâche vont aussi dans son bilan.
     *
     * `$mode` à `Grouped` : seulement le bilan (le rappel de ce qui ne bouge plus). Sans bilan, ce qui devait y aller
     * est seulement noté (`NoticeMode::Skipped`).
     *
     * @param  array<string, mixed>  $text  `line`, et selon le cas `excerpt`, `headline`, `action`, `closes_on`, `button`, `message`
     */
    /**
     * @param  bool  $inDigest  une information qui va aussi dans le bilan (les nouvelles « En cours » d'un ticket)
     */
    private static function send(Authenticatable $user, NoticeEvent $event, Trackable $subject, string $key, array $text, ?RecipientRole $role, NoticeTone $tone, bool $forceMail = false, ?NoticeMode $mode = null, bool $inDigest = false): void
    {
        if (! method_exists($user, 'notify')) {
            return;
        }

        $role ??= RecipientRole::Primary;
        $task = $subject instanceof ProjectTask;
        // Une tâche qui informe va dans le bilan de la semaine ; le reste (les tickets, ce qu'on attend du Support sur une tâche), dans celui du matin.
        $digest = $task && $tone !== NoticeTone::Action ? NoticeChannels::WEEKLY : NoticeChannels::DIGEST;
        $wantsDigest = $digest === NoticeChannels::WEEKLY ? NoticeChannels::weekly($user) : NoticeChannels::digest($user);
        $channels = [];

        if ($role === RecipientRole::Secondary || $mode === NoticeMode::Grouped) {
            $mode = NoticeMode::Grouped;
        } else {
            if (NoticeChannels::bell()) {
                $channels[] = NoticeChannels::APP;
            }

            $mailed = $forceMail || ($tone === NoticeTone::Action && NoticeChannels::mail($user));

            if ($mailed) {
                $channels[] = NoticeChannels::MAIL;
            }

            $mode = (! $mailed && $tone === NoticeTone::Action) || $tone === NoticeTone::Outcome || ($task && $tone === NoticeTone::Info) || $inDigest
                ? NoticeMode::Grouped
                : NoticeMode::Immediate;
        }

        if ($mode === NoticeMode::Grouped && ! $wantsDigest) {
            $mode = $channels === [] ? NoticeMode::Skipped : NoticeMode::Immediate;
        }

        if ($mode === NoticeMode::Immediate && $channels === []) {
            $mode = NoticeMode::Skipped;
        }

        $notice = Notice::query()->createOrFirst(
            ['user_id' => (string) $user->getAuthIdentifier(), 'key' => $key],
            [
                'event' => $event,
                'subject_type' => $subject->getMorphClass(),
                'subject_id' => $subject->getKey(),
                'mode' => $mode,
                'data' => array_filter([
                    'kind' => $subject->kind(),
                    'ref' => $subject->number,
                    'title' => $subject->title,
                    'state' => $subject->state->getLabel(),
                    'priority' => $subject instanceof Ticket && $tone === NoticeTone::Action && Viewpoint::isSupport($user) ? $subject->priority?->getLabel() : null,
                    'project' => $task ? $subject->project?->title : null,
                    'role' => $role->value,
                    'tone' => $tone->value,
                    'digest' => $digest,
                    ...$text,
                ], fn (mixed $value): bool => $value !== null && $value !== ''),
                'sent_at' => $mode === NoticeMode::Grouped ? null : now(),
                'created_at' => now(),
            ],
        );

        if ($notice->wasRecentlyCreated && $channels !== []) {
            $user->notify(new NoticeNotification($notice, $channels));
        }
    }

    /**
     * Ce qu'on attend de qui reçoit la main par ce passage : le titre court (objet du courriel), l'action, la date de
     * clôture automatique quand c'est au demandeur, le libellé du bouton.
     *
     * @return array<string, string|null>
     */
    private static function expected(Ticket $ticket, string $move, ?Actor $actor, Authenticatable $user): array
    {
        $who = self::who($actor, short: true);

        return match ($move) {
            'transmit' => [
                'headline' => __('filament-tma::notifications.ticket.new_request', ['who' => $who]),
                'action' => __('filament-tma::notifications.ticket.new_request_hint'),
                'button' => __('filament-tma::notifications.open_request'),
            ],
            'answer' => [
                'headline' => __('filament-tma::notifications.ticket.answered_title', ['who' => $who]),
                'action' => __('filament-tma::notifications.ticket.answered_hint'),
                'button' => __('filament-tma::notifications.open_ticket'),
            ],
            'reopen' => [
                'headline' => __('filament-tma::notifications.ticket.reopened_title', ['who' => $who]),
                'action' => __('filament-tma::notifications.ticket.reopened_hint'),
                'button' => __('filament-tma::notifications.open_ticket'),
            ],
            'resume', 'auto-resume' => [
                'headline' => __('filament-tma::notifications.ticket.resumed_title'),
                'action' => __('filament-tma::notifications.ticket.resumed_hint'),
                'button' => __('filament-tma::notifications.open_ticket'),
            ],
            'publish', 'auto-publish' => match ($ticket->opening) {
                TicketOpening::Outreach => [
                    'headline' => __('filament-tma::notifications.ticket.addressed_title'),
                    ...self::expectedNow($ticket, $user, AwaitingRequester::class),
                ],
                TicketOpening::OnBehalf => [
                    'headline' => __('filament-tma::notifications.ticket.on_behalf_title'),
                    'action' => __('filament-tma::notifications.ticket.on_behalf_hint'),
                    'button' => __('filament-tma::notifications.view_ticket'),
                ],
                default => [
                    'headline' => __('filament-tma::notifications.ticket.notice_title'),
                    'action' => __('filament-tma::notifications.ticket.notice_hint'),
                    'button' => __('filament-tma::notifications.view_ticket'),
                ],
            },
            'request-answer', 'submit-for-validation' => [
                'headline' => $move === 'request-answer' ? __('filament-tma::notifications.ticket.awaiting_title') : __('filament-tma::notifications.ticket.resolved_title'),
                ...self::expectedNow($ticket, $user, $move === 'request-answer' ? AwaitingRequester::class : PendingValidation::class),
            ],
            default => [
                'headline' => __('filament-tma::notifications.ticket.waiting_title'),
                ...self::expectedNow($ticket, $user),
            ],
        };
    }

    /**
     * Ce qu'on attend de qui a la main, selon l'état du ticket (une relance, un passage sans texte prévu).
     *
     * @param  class-string<TicketState>|null  $state  l'état à considérer, s'il n'est pas encore celui du ticket
     * @return array<string, string|null>
     */
    private static function expectedNow(Ticket $ticket, Authenticatable $user, ?string $state = null): array
    {
        $state ??= $ticket->state::class;
        $closesOn = config('filament-tma.auto_close.enabled', true) && in_array($state, [AwaitingRequester::class, PendingValidation::class], true)
            ? now()->addDays((int) config('filament-tma.auto_close.after_days', 28))
            : null;

        return [
            ...match ($state) {
                AwaitingRequester::class => ['action' => __('filament-tma::notifications.ticket.hint_question'), 'button' => __('filament-tma::common.reply')],
                PendingValidation::class => ['action' => __('filament-tma::notifications.ticket.hint_validate'), 'button' => __('filament-tma::notifications.ticket.validate_action')],
                default => ['action' => __('filament-tma::notifications.ticket.hint_default'), 'button' => __('filament-tma::notifications.open_ticket')],
            },
            'closes_on' => $closesOn?->format(\DateTimeInterface::ATOM),
        ];
    }

    /** Ce qu'un passage dit, pour le citer : le message écrit avec lui, ou son motif. */
    private static function transitionExcerpt(Trackable $subject, StateTransition $transition): ?string
    {
        $message = $subject->entries()->where('meta->transition', $transition->ulid)->oldest('id')->first();

        return self::excerpt($message?->body ?? $transition->reason);
    }

    private static function excerpt(?string $html): ?string
    {
        $text = Str::squish(Html::toText($html));

        return $text === '' ? null : Str::limit($text, 300);
    }

    /**
     * Qui a fait quelque chose : son nom, et d'où il vient s'il n'est pas d'ici (« Léo Labarbe (EDM) » vu du Support,
     * « Charles (Support) » vu du client) ; personne, le Support (un automatisme). `$short` : vu du client, une personne
     * du Support est « le Support » (l'objet d'un courriel).
     */
    private static function who(?Actor $actor, bool $short = false): string
    {
        if ($actor === null) {
            return __('filament-tma::notifications.the_support');
        }

        $team = $actor->team();

        if ($short && $team !== null && Viewpoint::isClient()) {
            return __('filament-tma::notifications.the_support');
        }

        return $team !== null ? "{$actor->name} ({$team})" : (string) $actor->name;
    }

    /** Ce que dit un passage à une personne, selon que le ticket l'attend ou non. */
    private static function moveLine(Ticket $ticket, StateTransition $transition, bool $holds): string
    {
        $replace = ['who' => self::who($transition->actor)];

        return match (true) {
            $transition->move === 'request-answer' => $holds ? __('filament-tma::notifications.moves.awaiting', $replace) : __('filament-tma::notifications.moves.request_answer', $replace),
            $transition->move === 'submit-for-validation' => $holds ? __('filament-tma::notifications.moves.resolved_yours', $replace) : __('filament-tma::notifications.moves.resolved', $replace),
            $transition->move === 'transmit' => $holds ? __('filament-tma::notifications.moves.transmitted_to_you', $replace) : __('filament-tma::notifications.moves.transmitted', $replace),
            $transition->move === 'answer' => __('filament-tma::notifications.moves.answered', $replace),
            $transition->move === 'progress' => $transition->from_state === Submitted::getMorphClass()
                ? __('filament-tma::notifications.moves.started', $replace)
                : __('filament-tma::notifications.moves.progress', $replace),
            $transition->move === 'reopen' => $holds ? __('filament-tma::notifications.moves.reopened_yours', $replace) : __('filament-tma::notifications.moves.reopened', $replace),
            $transition->move === 'pause' => __('filament-tma::notifications.moves.paused', $replace),
            in_array($transition->move, ['resume', 'auto-resume'], true) => __('filament-tma::notifications.moves.resumed'),
            $transition->move === 'validate' => __('filament-tma::notifications.moves.validated', $replace),
            $transition->move === 'force-close' => __('filament-tma::notifications.moves.force_closed', $replace),
            $transition->move === 'force-return' => __('filament-tma::notifications.moves.force_returned', $replace),
            $transition->move === 'take-over' => $holds ? __('filament-tma::notifications.moves.took_over_you') : __('filament-tma::notifications.moves.took_over', $replace),
            $transition->move === 'cancel' => __('filament-tma::notifications.moves.cancelled', $replace),
            $transition->move === 'refuse' => __('filament-tma::notifications.moves.refused', $replace),
            $transition->move === 'auto-close' => __('filament-tma::notifications.moves.auto_closed'),
            in_array($transition->move, ['publish', 'auto-publish'], true) => match ($ticket->opening) {
                TicketOpening::OnBehalf => __('filament-tma::notifications.moves.opened_on_behalf'),
                TicketOpening::Outreach => __('filament-tma::notifications.moves.opened_addressed', $replace),
                TicketOpening::Notice => __('filament-tma::notifications.moves.opened_notice', $replace),
                default => __('filament-tma::notifications.moves.opened_for_you'),
            },
            default => __('filament-tma::notifications.task.moved', [...$replace, 'move' => rescue(fn (): string => app(TicketWorkflow::class)->move($transition->move)->labelFor($ticket), $transition->move, false)]),
        };
    }

    /**
     * Qui peut prendre un ticket nouveau : les membres du Support, dans le maître (une application cliente ne traite
     * rien ; le maître prévient les siens).
     *
     * @return Collection<string, Authenticatable>
     */
    private static function mayTakeCharge(): Collection
    {
        return self::keyed(Tma::userModel()::query()->lazy()
            ->filter(fn (Authenticatable $user): bool => Addressables::isSupportMember($user))
            ->collect());
    }

    /**
     * @param  Collection<int, Authenticatable|null>  $users
     * @return Collection<string, Authenticatable>
     */
    private static function keyed(Collection $users): Collection
    {
        return $users->filter()->keyBy(fn (Authenticatable $user): string => (string) $user->getAuthIdentifier());
    }

    private static function localUser(?Actor $actor): ?Authenticatable
    {
        return $actor?->userHere();
    }

    /** Une tâche a ses personnes du client ici : dans une application cliente, ou pour un client hébergé. */
    private static function reachesClient(ProjectTask $task): bool
    {
        return Tma::isClient() || HostedClients::isHosted($task->clientInstanceUid());
    }

    /**
     * Les destinataires d'une tâche qui la suivent en clients, chacun de son point de vue.
     *
     * @return \Generator<int, array{user: Authenticatable, actor: Actor, role: RecipientRole}>
     */
    private static function clients(ProjectTask $task): \Generator
    {
        return self::each(app(Recipients::class)->local($task)->filter(fn (array $row): bool => Viewpoint::isClient($row['user'])));
    }

    /**
     * Une personne après l'autre, chacune de son point de vue (`Viewpoint`) : dans la boucle, « le Support », les noms
     * et les états se disent comme elle les lit, qui que soit l'auteur de ce qu'on lui apprend.
     *
     * @template T of Authenticatable|array{user: Authenticatable}
     *
     * @param  iterable<array-key, T>  $people
     * @return \Generator<array-key, T>
     */
    private static function each(iterable $people): \Generator
    {
        foreach ($people as $key => $person) {
            $leave = Viewpoint::enter(is_array($person) ? $person['user'] : $person);

            try {
                yield $key => $person;
            } finally {
                $leave();
            }
        }
    }
}
