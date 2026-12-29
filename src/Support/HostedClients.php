<?php

namespace CharlesStOlive\FilamentTma\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;

/**
 * Les clients hébergés dans le maître et les comptes de leurs personnes (docs/ESPACE-EXT.md), lus une fois par requête ou
 * par tâche de la file. Lus en base sans passer par les modèles : ceux-ci se filtrent avec ce qu'on trouve ici.
 */
final class HostedClients
{
    /** @var array<string, array{prefix: ?string, active: bool}>|null par identifiant */
    private ?array $clients = null;

    /** @var array<string, array{uid: string, open: bool}>|null par utilisateur */
    private ?array $users = null;

    public static function flush(): void
    {
        app()->forgetInstance(self::class);
    }

    public static function isHosted(?string $uid): bool
    {
        return $uid !== null && array_key_exists($uid, app(self::class)->clients());
    }

    /** @return array<int, string> les identifiants des clients hébergés */
    public static function uids(): array
    {
        return array_map('strval', array_keys(app(self::class)->clients()));
    }

    /** Le début des numéros de ses demandes (« ABC »). */
    public static function ticketPrefix(string $uid): ?string
    {
        return app(self::class)->clients()[$uid]['prefix'] ?? null;
    }

    /**
     * Le client de cette personne : son identifiant ; vide si elle a un compte qui n'ouvre plus rien (fermé, client
     * inactif ou plus hébergé) ; null si elle n'a pas de compte de client.
     */
    public static function uidFor(Authenticatable $user): ?string
    {
        $account = app(self::class)->users()[(string) $user->getAuthIdentifier()] ?? null;

        return match (true) {
            $account === null => null,
            ! $account['open'] || ! (app(self::class)->clients()[$account['uid']]['active'] ?? false) => '',
            default => $account['uid'],
        };
    }

    /** @return array<int, string> les personnes de ce client dont le compte est ouvert */
    public static function userIds(string $uid): array
    {
        return array_map('strval', array_keys(array_filter(app(self::class)->users(), fn (array $user): bool => $user['uid'] === $uid && $user['open'])));
    }

    /** Cette personne a, ou a eu, un compte chez ce client. */
    public static function hasUser(string $uid, string $userId): bool
    {
        return (app(self::class)->users()[$userId]['uid'] ?? null) === $uid;
    }

    /** @return array<string, array{prefix: ?string, active: bool}> */
    private function clients(): array
    {
        if (! Tma::isMaster()) {
            return [];
        }

        return $this->clients ??= DB::table('tma_instances')->where('is_hosted', true)->get(['uid', 'ticket_prefix', 'is_active'])
            ->mapWithKeys(fn (object $row): array => [$row->uid => ['prefix' => $row->ticket_prefix, 'active' => (bool) $row->is_active]])->all();
    }

    /** @return array<string, array{uid: string, open: bool}> */
    private function users(): array
    {
        if (! Tma::isMaster()) {
            return [];
        }

        return $this->users ??= DB::table('tma_hosted_users')->join('tma_instances', 'tma_instances.id', '=', 'tma_hosted_users.instance_id')
            ->get(['tma_hosted_users.user_id', 'tma_hosted_users.disabled_at', 'tma_instances.uid'])
            ->mapWithKeys(fn (object $row): array => [(string) $row->user_id => ['uid' => $row->uid, 'open' => $row->disabled_at === null]])->all();
    }
}
