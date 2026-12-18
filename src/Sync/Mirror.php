<?php

namespace CharlesStOlive\FilamentTma\Sync;

use CharlesStOlive\FilamentTma\Contracts\Trackable;
use CharlesStOlive\FilamentTma\Enums\EntryType;
use CharlesStOlive\FilamentTma\Enums\SyncStatus;
use CharlesStOlive\FilamentTma\Events\SnapshotMirrored;
use CharlesStOlive\FilamentTma\Models\Actor;
use CharlesStOlive\FilamentTma\Models\Agent;
use CharlesStOlive\FilamentTma\Models\Entry;
use CharlesStOlive\FilamentTma\Models\Project;
use CharlesStOlive\FilamentTma\Models\ProjectTask;
use CharlesStOlive\FilamentTma\Models\StateTransition;
use CharlesStOlive\FilamentTma\Models\Ticket;
use CharlesStOlive\FilamentTma\Support\Html;
use CharlesStOlive\FilamentTma\Support\Notifier;
use CharlesStOlive\FilamentTma\Support\Tma;
use CharlesStOlive\FilamentTma\Support\Attachments;
use CharlesStOlive\FilamentTma\Support\Uploads;
use CharlesStOlive\FilamentTma\Workflow\Recipients;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\HasMedia;

/**
 * Recopie ici ce que l'autre application a envoyé (format de `Payload`). Tout est indexé par les ulid globaux :
 * recevoir deux fois la même chose ne crée rien de plus (CDC §15.6). La recopie ne relance pas le workflow : elle
 * reproduit le résultat obtenu là où il s'est fait.
 */
final class Mirror
{
    /** @param  array<string, mixed>|null  $payload */
    public static function actor(?array $payload): ?Actor
    {
        if ($payload === null) {
            return null;
        }

        $here = Tma::isHere($payload['instance_uid'] ?? null);

        // Une personne d'ici garde son nom d'ici : la copie de l'autre application peut dater d'avant un changement.
        if ($here && ($user = Tma::userModel()::query()->find($payload['id'])) !== null) {
            return Actor::forUser($user);
        }

        $actor = Actor::fromInstance(
            (string) $payload['instance_uid'],
            (string) $payload['id'],
            (string) ($payload['name'] ?? $payload['email'] ?? $payload['id']),
            $payload['email'] ?? null,
            $here ? $payload['id'] : null,
        );

        // Client : un membre du Support relié ici prend aussi son nom à jour (« Contact au Support »…).
        $agent = Tma::isClient() && ! $here
            ? Agent::query()->where('master_uid', $actor->instance_uid)->where('master_user_id', $actor->remote_id)->first()
            : null;

        if ($agent?->fill(['name' => $actor->name, 'email' => $actor->email ?? $agent->email])->isDirty()) {
            $agent->save();
        }

        return $actor;
    }

    /**
     * Les champs d'un ticket. Une version plus ancienne que celle déjà reçue ne remplace pas les champs.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $overrides  ce que l'application qui reçoit décide elle-même (mode, client…)
     */
    public static function ticket(array $payload, array $overrides = []): Ticket
    {
        $ticket = Ticket::withTrashed()->firstOrNew(['ulid' => $payload['ulid']]);

        if ($ticket->exists && (int) ($payload['version'] ?? 0) < (int) $ticket->sync_version) {
            return $ticket;
        }

        $time = $payload['time'] ?? null;

        $ticket->forceFill([
            ...Arr::only($payload, [
                'number', 'source_instance_uid', 'created_on_instance_uid', 'title', 'description', 'priority',
                'state', 'opening',
            ]),
            ...self::dates($payload, [
                'submitted_at', 'taken_at', 'waiting_since', 'paused_until', 'validation_requested_at', 'closed_at',
                'cancelled_at', 'last_activity_at', 'auto_close_warned_at',
            ]),
            // La tâche dont il vient, si on la connaît ici ; une application d'avant les liens ne l'envoie pas.
            ...(array_key_exists('task_ulid', $payload) ? [
                'task_id' => filled($payload['task_ulid']) ? ProjectTask::query()->where('ulid', $payload['task_ulid'])->value('id') : null,
            ] : []),
            ...self::ticketProject($ticket, $payload),
            ...self::nonBillable($payload),
            'requester_actor_id' => self::actor($payload['requester'])?->getKey(),
            'assignee_actor_id' => self::actor($payload['assignee'] ?? null)?->getKey(),
            'created_by_actor_id' => self::actor($payload['created_by'] ?? $payload['requester'])?->getKey(),
            'sync_version' => (int) ($payload['version'] ?? 0),
            'sync_status' => SyncStatus::Synced,
            'synced_at' => now(),
            'last_sync_error' => null,
            ...(! Tma::isMaster() && is_array($time) ? [
                'time_total_minutes' => (int) ($time['total_minutes'] ?? 0),
                'time_by_month' => $time['by_month'] ?? [],
            ] : []),
            ...$overrides,
        ]);

        if (! $ticket->exists && isset($payload['created_at'])) {
            $ticket->created_at = Carbon::parse($payload['created_at']);
        }

        $ticket->save();

        return $ticket;
    }

    /**
     * Le projet d'un ticket reçu (`project_ulid`), s'il est connu ici et qu'il est celui de l'application du ticket.
     * C'est le Support qui range un ticket dans un projet : le client prend toujours ce que dit le maître ; le maître ne
     * le prend du client qu'à la transmission (un ticket créé dans un projet), puis garde le sien. Une application
     * d'avant les projets des tickets ne l'envoie pas : rien ne change.
     *
     * @param  array<string, mixed>  $payload
     * @return array{project_id?: int|null}
     */
    private static function ticketProject(Ticket $ticket, array $payload): array
    {
        if (! array_key_exists('project_ulid', $payload) || (Tma::isMaster() && $ticket->exists)) {
            return [];
        }

        return ['project_id' => filled($payload['project_ulid'])
            ? Project::query()->where('ulid', $payload['project_ulid'])->where('target_instance_uid', $payload['source_instance_uid'] ?? $ticket->source_instance_uid)->value('id')
            : null];
    }

    /**
     * L'option « Non facturable » : le Support la pose, le client la reçoit ; le maître ne la prend jamais d'un client.
     * Un maître d'avant l'option ne l'envoie pas : rien ne change. Elle ne prévient personne (`taskFacts()`).
     *
     * @param  array<string, mixed>  $payload
     * @return array{non_billable?: bool}
     */
    private static function nonBillable(array $payload): array
    {
        return Tma::isMaster() || ! array_key_exists('non_billable', $payload) ? [] : ['non_billable' => (bool) $payload['non_billable']];
    }

    /**
     * Une tâche projet, reçue du maître (le seul à en créer). Une version plus ancienne ne remplace pas les champs.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $overrides
     */
    public static function task(array $payload, array $overrides = []): ProjectTask
    {
        $task = ProjectTask::withTrashed()->firstOrNew(['ulid' => $payload['ulid']]);

        if ($task->exists && (int) ($payload['version'] ?? 0) < (int) $task->sync_version) {
            return $task;
        }

        $time = $payload['time'] ?? null;

        $task->forceFill([
            ...Arr::only($payload, ['number', 'target_instance_uid', 'title', 'description', 'state', 'starts_on', 'due_on']),
            'project_id' => self::project($payload['project'] ?? null, (string) $payload['target_instance_uid'])?->getKey(),
            ...self::dates($payload, ['published_at', 'done_at', 'cancelled_at', 'last_activity_at', 'deleted_at']),
            ...self::nonBillable($payload),
            'assignee_actor_id' => self::actor($payload['assignee'] ?? null)?->getKey(),
            'created_by_actor_id' => self::actor($payload['created_by'] ?? null)?->getKey(),
            'sync_version' => (int) ($payload['version'] ?? 0),
            'sync_status' => SyncStatus::Synced,
            'synced_at' => now(),
            'last_sync_error' => null,
            ...(! Tma::isMaster() && is_array($time) ? [
                'time_total_minutes' => (int) ($time['total_minutes'] ?? 0),
                'time_by_month' => $time['by_month'] ?? [],
            ] : []),
            ...$overrides,
        ]);

        if (! $task->exists && isset($payload['created_at'])) {
            $task->created_at = Carbon::parse($payload['created_at']);
        }

        $task->save();

        return $task;
    }

    /**
     * Une entrée de la chronologie, telle que l'application qui fait autorité la connaît : son texte, son état
     * (modifiée, archivée, supprimée), ses fichiers. Son auteur et son origine ne changent jamais. Une note garde le numéro reçu,
     * sauf s'il est déjà pris ici par une autre : elle prend alors le suivant.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function entry(Trackable $ticket, array $payload): Entry
    {
        $type = EntryType::from($payload['type']);
        $entry = Entry::withTrashed()->firstOrNew(['ulid' => $payload['ulid']]);

        if ($entry->exists && ($entry->subject_type !== $ticket->getMorphClass() || (int) $entry->subject_id !== (int) $ticket->getKey())) {
            throw ValidationException::withMessages(['ulid' => __('filament-tma::sync.errors.entry_other_ticket')]);
        }

        // Une réponse répond à un message de premier niveau ; une note commente un message de premier niveau, ou le
        // ticket entier (ce que devient la réponse à une note d'une application plus ancienne).
        $parent = filled($payload['parent_ulid'] ?? null)
            ? $ticket->entries()->messages()->where('ulid', $payload['parent_ulid'])->whereNull('parent_id')->first()
            : null;

        $entry->forceFill([
            'subject_type' => $ticket->getMorphClass(),
            'subject_id' => $ticket->getKey(),
            'parent_id' => $parent?->getKey(),
            'type' => $type,
            'body' => (string) ($payload['body'] ?? ''),
            'meta' => $payload['meta'] ?? null,
            'private' => $type === EntryType::Note && (bool) ($payload['private'] ?? false),
            // Une application d'avant la modification des entrées ne les envoie pas : ce qu'on sait ici reste.
            ...collect(['edited_at', 'archived_at', 'deleted_at'])
                ->filter(fn (string $key): bool => array_key_exists($key, $payload))
                ->mapWithKeys(fn (string $key): array => [$key => self::date($payload[$key])])
                ->all(),
        ]);

        if ($type !== EntryType::Note) {
            $entry->archived_at = null;
        }

        if (! $entry->exists) {
            $entry->author_actor_id = self::actor($payload['author'])->getKey();
            $entry->origin_instance_uid = $payload['origin_instance_uid'];
            $entry->origin = $payload['origin'] ?? 'api';

            if (isset($payload['created_at'])) {
                $entry->created_at = Carbon::parse($payload['created_at']);
            }
        }

        if ($type === EntryType::Note) {
            $number = (int) ($payload['number'] ?? 0);
            $taken = $number > 0 && Entry::withTrashed()
                ->where('subject_type', $ticket->getMorphClass())->where('subject_id', $ticket->getKey())
                ->notes()->where('number', $number)
                ->when($entry->exists, fn ($q) => $q->whereKeyNot($entry->getKey()))
                ->exists();

            if ($number > 0 && ! $taken) {
                $entry->number = $number;
            }
        }

        $entry->save();

        if (! empty($payload['files'])) {
            self::files($entry, $payload['files']);
        }

        if (array_key_exists('file_uuids', $payload)) {
            self::keepFiles($entry, (array) $payload['file_uuids']);
        }

        return $entry;
    }

    /**
     * Une entrée envoyée par une application qui ne fait pas autorité sur ce ticket : elle crée et change ses propres
     * entrées ; sur celles d'ici, elle ne fait qu'archiver ou ressortir une note. Un message ne change plus quand
     * quelqu'un d'autre a écrit après lui.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function entryFrom(string $instanceUid, Trackable $ticket, array $payload): Entry
    {
        $entry = Entry::withTrashed()->where('ulid', $payload['ulid'] ?? null)->first();

        if ($entry === null) {
            return self::entry($ticket, $payload);
        }

        if ($entry->subject_type !== $ticket->getMorphClass() || (int) $entry->subject_id !== (int) $ticket->getKey()) {
            throw ValidationException::withMessages(['ulid' => __('filament-tma::sync.errors.entry_other_ticket')]);
        }

        if ($entry->origin_instance_uid !== $instanceUid) {
            if ($entry->isNote() && ! $entry->trashed() && array_key_exists('archived_at', $payload)) {
                $entry->forceFill(['archived_at' => self::date($payload['archived_at'])])->save();
            }

            return $entry;
        }

        if (! $entry->isNote() && Html::clean((string) ($payload['body'] ?? '')) !== $entry->body && ! $entry->isStillEditable()) {
            throw ValidationException::withMessages(['body' => __('filament-tma::sync.errors.message_locked')]);
        }

        return self::entry($ticket, $payload);
    }

    /**
     * Un projet reçu, seul (`POST sync`, `kind` = `project`) ou avec une de ses tâches : créé au besoin, mis à jour,
     * supprimé ici s'il l'a été dans le maître (`deleted_at`). Une application d'avant les projets envoyait un simple
     * libellé : il devient un projet, retrouvé par son titre.
     *
     * @param  array<string, mixed>|string|null  $payload
     */
    public static function project(array|string|null $payload, string $targetInstanceUid): ?Project
    {
        if (blank($payload)) {
            return null;
        }

        if (is_string($payload)) {
            return Project::query()->firstOrCreate(['target_instance_uid' => $targetInstanceUid, 'title' => $payload]);
        }

        // Chez le client, un projet issu de l'ancien libellé (migration `create_tma_projects_table`) prend l'identité
        // de celui du maître au premier envoi, plutôt que d'en doubler un.
        $project = Project::withTrashed()->where('ulid', $payload['ulid'])->first()
            ?? (Tma::isClient() ? Project::query()->where('target_instance_uid', $targetInstanceUid)->where('title', $payload['title'])->first() : null)
            ?? new Project;
        $project->forceFill([
            'ulid' => $payload['ulid'],
            'target_instance_uid' => $targetInstanceUid,
            'title' => (string) $payload['title'],
            'description' => $payload['description'] ?? null,
            // Un maître d'avant les fourchettes et les participants ne les envoie pas : ce qu'on sait ici reste.
            ...Arr::only($payload, ['estimate_min_days', 'estimate_max_days']),
            'deleted_at' => self::date($payload['deleted_at'] ?? null),
        ])->save();

        if (array_key_exists('members', $payload)) {
            $project->members()->sync(collect((array) $payload['members'])
                ->map(fn (array $member): ?int => self::actor($member)?->getKey())
                ->filter()->unique()->values()->all());
        }

        return $project;
    }

    /** @param  array<string, mixed>  $payload */
    public static function transition(Trackable $ticket, array $payload): StateTransition
    {
        $transition = StateTransition::query()->firstOrNew(['ulid' => $payload['ulid']]);

        if (! $transition->exists) {
            $transition->forceFill([
                'subject_type' => $ticket->getMorphClass(),
                'subject_id' => $ticket->getKey(),
                'move' => $payload['move'],
                'from_state' => $payload['from_state'] ?? null,
                'to_state' => $payload['to_state'],
                'actor_id' => self::actor($payload['actor'] ?? null)?->getKey(),
                'origin_instance_uid' => $payload['origin_instance_uid'],
                'origin' => $payload['origin'] ?? 'api',
                'reason' => $payload['reason'] ?? null,
                'created_at' => isset($payload['created_at']) ? Carbon::parse($payload['created_at']) : now(),
            ])->save();
        }

        return $transition;
    }

    /**
     * Un état complet (`Payload::snapshot()`) : le ticket, ses transitions, ses entrées. Ce qui n'était pas encore
     * ici est annoncé (`SnapshotMirrored`), pour prévenir les utilisateurs d'ici.
     *
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $overrides
     * @return array{ticket: Trackable, missing_media: array<int, string>}
     */
    public static function snapshot(array $snapshot, array $overrides = []): array
    {
        $isTask = ($snapshot['kind'] ?? 'ticket') === 'task';
        $before = $isTask ? ProjectTask::query()->where('ulid', $snapshot['task']['ulid'] ?? null)->first() : null;
        $before = $before !== null ? self::taskFacts($before) : null;

        $ticket = $isTask
            ? self::task($snapshot['task'], $overrides)
            : self::ticket($snapshot['ticket'], $overrides);

        // Ses pièces jointes : celles retirées là-bas partent d'ici ; s'il en manque, son ulid les réclame.
        $missing = self::subjectFiles($ticket, (array) ($isTask ? $snapshot['task'] : $snapshot['ticket']));

        $newTransitions = [];

        foreach ($snapshot['transitions'] ?? [] as $payload) {
            $transition = self::transition($ticket, $payload);

            if ($transition->wasRecentlyCreated) {
                $newTransitions[] = $transition;
            }
        }

        // Les réponses après leur message : le parent doit exister.
        $entries = collect($snapshot['entries'] ?? [])->sortBy(fn (array $entry): int => filled($entry['parent_ulid'] ?? null) ? 1 : 0);
        $newEntries = [];
        $withdrawn = [];

        foreach ($entries as $payload) {
            // Une question qu'on connaissait ouverte, et que le Support a retirée.
            $known = filled($payload['meta']['question']['withdrawn_at'] ?? null) ? Entry::query()->where('ulid', $payload['ulid'])->first() : null;
            $entry = self::entry($ticket, $payload);

            if ($entry->wasRecentlyCreated) {
                $newEntries[] = $entry;
            }

            if ($known !== null && blank($known->meta['question']['withdrawn_at'] ?? null)) {
                $withdrawn[] = $entry;
            }

            if (empty($payload['files']) && self::lacksFiles($entry, $payload)) {
                $missing[] = $entry->ulid;
            }
        }

        // Les destinataires tels que le maître les connaît ; ceux ajoutés sans autre nouveauté l'apprennent.
        $newRecipients = array_key_exists('recipients', $snapshot) ? app(Recipients::class)->mirror($ticket, (array) $snapshot['recipients']) : [];

        if ($newTransitions !== [] || $newEntries !== []) {
            event(new SnapshotMirrored($ticket->refresh(), $newTransitions, $newEntries));
        } elseif ($newRecipients !== []) {
            Notifier::recipientsAdded($ticket, $newRecipients);
        } elseif ($before !== null && $ticket instanceof ProjectTask) {
            // Une tâche modifiée par le Support, ou du temps saisi dessus, sans passage ni message.
            $after = self::taskFacts($ticket->refresh());
            $fields = array_keys(array_diff_assoc(Arr::except($after, 'minutes'), Arr::except($before, 'minutes')));

            if ($fields !== [] || $after['minutes'] !== $before['minutes']) {
                Notifier::taskChanged($ticket, $fields, $before['minutes']);
            }
        }

        foreach ($withdrawn as $question) {
            Notifier::questionWithdrawn($question);
        }

        return ['ticket' => $ticket, 'missing_media' => $missing];
    }

    /**
     * Les fichiers reçus (en base64), rangés une seule fois chacun (`remote_uuid`). Ils suivent les règles de la
     * collection : un type hors de la liste blanche est refusé.
     *
     * @param  array<int, array<string, mixed>>  $files
     */
    public static function files(HasMedia $model, array $files): void
    {
        $known = $model->getMedia(Entry::ATTACHMENTS_COLLECTION)->map(fn ($media): string => Uploads::uuidOf($media))->all();
        $maxBytes = (int) config('filament-tma.attachments.max_size_kb', 10240) * 1024;

        foreach ($files as $file) {
            if (in_array($file['uuid'] ?? null, $known, true)) {
                continue;
            }

            $content = base64_decode((string) ($file['content'] ?? ''), true);

            if ($content === false || strlen($content) > $maxBytes) {
                throw ValidationException::withMessages(['files' => __('filament-tma::sync.errors.file', ['name' => $file['file_name'] ?? '?'])]);
            }

            // Les mêmes contrôles que pour un fichier joint ici : type réel, extension, macros.
            $fileName = Uploads::safeFileName(basename((string) ($file['file_name'] ?? 'fichier')));
            Attachments::assertAcceptable(Attachments::problemInContent($content, $fileName), 'files');

            $model->addMediaFromString($content)
                ->usingName((string) ($file['name'] ?? 'fichier'))
                ->usingFileName($fileName)
                ->withCustomProperties(['remote_uuid' => $file['uuid'] ?? null])
                ->toMediaCollection(Entry::ATTACHMENTS_COLLECTION);
        }

        Uploads::fresh($model);
    }

    /**
     * Les pièces jointes d'un ticket ou d'une tâche reçus (`Payload::fileList()`) : on retire celles qui n'y sont plus ;
     * s'il en manque, l'ulid du ticket ou de la tâche s'ajoute aux fichiers réclamés (`missing_media`), et l'envoyeur les
     * pousse à part (`media/task/{ulid}`). Une application d'avant cet envoi ne dit rien : rien ne change.
     *
     * @param  array<string, mixed>  $payload
     * @return array<int, string>
     */
    private static function subjectFiles(Trackable $subject, array $payload): array
    {
        if (! $subject instanceof HasMedia || ! array_key_exists('file_uuids', $payload)) {
            return [];
        }

        self::keepFiles($subject, (array) $payload['file_uuids']);

        return self::lacksFiles($subject, $payload) ? [$subject->ulid] : [];
    }

    /**
     * Il manque ici des fichiers de la liste reçue (`file_uuids`) ; d'une application d'avant cette liste, on n'a que
     * leur nombre (`files_count`).
     *
     * @param  array<string, mixed>  $payload
     */
    private static function lacksFiles(HasMedia $model, array $payload): bool
    {
        $here = $model->getMedia(Entry::ATTACHMENTS_COLLECTION)->map(fn ($media): string => Uploads::uuidOf($media))->all();

        return array_key_exists('file_uuids', $payload)
            ? array_diff((array) $payload['file_uuids'], $here) !== []
            : (int) ($payload['files_count'] ?? 0) > count($here);
    }

    /**
     * Retire les fichiers qui ne sont plus dans la liste reçue (par identifiant : `Uploads::uuidOf()`).
     *
     * @param  array<int, string>  $uuids
     */
    public static function keepFiles(HasMedia $model, array $uuids): void
    {
        Uploads::remove($model, $model->getMedia(Entry::ATTACHMENTS_COLLECTION)
            ->map(fn ($media): string => Uploads::uuidOf($media))
            ->reject(fn (string $uuid): bool => in_array($uuid, $uuids, true))
            ->values()->all());
    }

    /** @return array<string, mixed> ce qu'on dit d'une tâche quand elle change : ses champs, et le temps passé (`minutes`) */
    private static function taskFacts(ProjectTask $task): array
    {
        return [
            'title' => (string) $task->title,
            'description' => (string) $task->description,
            'starts_on' => $task->starts_on?->toDateString(),
            'due_on' => $task->due_on?->toDateString(),
            'project_id' => $task->project_id === null ? null : (int) $task->project_id,
            'minutes' => (int) $task->time_total_minutes,
        ];
    }

    /** @return array<string, Carbon|null> */
    private static function dates(array $payload, array $keys): array
    {
        return collect($keys)->mapWithKeys(fn (string $key): array => [$key => self::date($payload[$key] ?? null)])->all();
    }

    private static function date(?string $value): ?Carbon
    {
        return $value === null || $value === '' ? null : Carbon::parse($value);
    }
}
