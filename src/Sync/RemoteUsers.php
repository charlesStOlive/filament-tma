<?php

namespace CharlesStOlive\FilamentTma\Sync;

use CharlesStOlive\FilamentTma\Models\Instance;
use CharlesStOlive\FilamentTma\Support\Addressables;
use CharlesStOlive\FilamentTma\Support\HostedClients;
use CharlesStOlive\FilamentTma\Support\Tma;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;

/**
 * Les correspondants du Support d'une application cliente (`GET users` : le droit d'écrire au Support), gardés en
 * cache `api.users_cache_ttl` secondes (addendum §5). Ceux d'un client hébergé ont leur compte ici : lus en base, sans cache.
 */
final class RemoteUsers
{
    /** @return array<int, array{id: string, name: string, email: string|null, service_desk: bool}> */
    public static function for(Instance $instance): array
    {
        if ($instance->is_hosted) {
            return self::hosted($instance);
        }

        return Cache::remember(
            self::key($instance),
            (int) config('filament-tma.api.users_cache_ttl', 3600),
            fn (): array => (new InstanceClient($instance))->users(),
        );
    }

    public static function forget(Instance $instance): void
    {
        Cache::forget(self::key($instance));
    }

    /** @return array<int, array{id: string, name: string, email: string|null, service_desk: bool}> */
    private static function hosted(Instance $instance): array
    {
        $users = Tma::userModel();

        return $users::query()->whereKey(HostedClients::userIds($instance->uid))->orderBy('name')->get()
            ->filter(fn (Authenticatable $user): bool => Addressables::isCorrespondent($user))
            ->map(fn (Authenticatable $user): array => [
                'id' => (string) $user->getAuthIdentifier(), 'name' => (string) $user->name, 'email' => $user->email, 'service_desk' => true,
            ])
            ->values()->all();
    }

    private static function key(Instance $instance): string
    {
        return 'filament-tma.users.'.$instance->uid;
    }
}
