<?php

namespace CharlesStOlive\FilamentTma\Support;

use CharlesStOlive\FilamentTma\Models\Instance;
use CharlesStOlive\FilamentTma\Models\Scopes\ClientScope;
use Filament\Facades\Filament;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;

/**
 * Le panel des clients hébergés (`hosted.panel` de la config, « ext »), dans le maître : ses utilisateurs y sont chez eux.
 *
 * Un administrateur du Support peut y entrer pour voir ce que voit un client : il le choisit (`observe()`), et y regarde
 * sans rien pouvoir écrire (`Viewpoint::mayWrite()`), sinon ses réponses passeraient pour celles du client.
 */
final class HostedPanel
{
    private const SESSION_KEY = 'filament-tma.observed_client';

    public static function id(): ?string
    {
        $id = config('filament-tma.hosted.panel');

        return Tma::isMaster() && filled($id) ? (string) $id : null;
    }

    /** Le panel, s'il existe dans cette application. */
    public static function panel(): ?Panel
    {
        return self::id() === null ? null : (Filament::getPanels()[self::id()] ?? null);
    }

    public static function is(Panel $panel): bool
    {
        return self::id() !== null && $panel->getId() === self::id();
    }

    public static function isCurrent(): bool
    {
        return self::id() !== null && Filament::getCurrentPanel()?->getId() === self::id();
    }

    /** Qui entre : une personne d'un client, si son compte est ouvert ; un administrateur du Support, pour regarder. */
    public static function admits(Authenticatable $user): bool
    {
        $uid = HostedClients::uidFor($user);

        return $uid !== null ? $uid !== '' : self::mayObserve($user);
    }

    /** Voir ce que voit un client : qui gère les applications clientes, et n'est pas lui-même un client. */
    public static function mayObserve(?Authenticatable $user): bool
    {
        return $user !== null && Tma::isMaster() && HostedClients::uidFor($user) === null
            && Gate::forUser($user)->allows('viewAny', Instance::class);
    }

    /** Il peut ouvrir l'espace d'un client pour le regarder : le droit de regarder, et l'entrée du panel. */
    public static function canOpenAsObserver(?Authenticatable $user): bool
    {
        return self::panel() !== null && self::mayObserve($user)
            && (! $user instanceof FilamentUser || $user->canAccessPanel(self::panel()));
    }

    /** @return array{clients: array<string, string>, current: ?string} les clients à regarder, et celui qu'on regarde */
    public static function choices(): array
    {
        $current = session(self::SESSION_KEY);

        return [
            // Le filtre ne laisserait voir que le client regardé.
            'clients' => Instance::query()->withoutGlobalScope(ClientScope::class)->where('is_hosted', true)->orderBy('name')->pluck('name', 'uid')->all(),
            'current' => is_string($current) && HostedClients::isHosted($current) ? $current : null,
        ];
    }

    public static function observe(Instance $instance): void
    {
        session()->put(self::SESSION_KEY, $instance->uid);
    }

    /** L'accueil du panel. */
    public static function url(): string
    {
        return Filament::getPanel(self::id())->route('pages.dashboard');
    }

    /**
     * Le client regardé dans ce panel par qui n'y a pas de compte ; vide tant qu'aucun n'est choisi : il n'y voit alors
     * rien. Null hors de ce panel, ou pour une autre personne que celle de la requête.
     */
    public static function observedUid(Authenticatable $user): ?string
    {
        if (! self::isCurrent() || (string) auth()->id() !== (string) $user->getAuthIdentifier()) {
            return null;
        }

        $uid = session(self::SESSION_KEY);

        return is_string($uid) && HostedClients::isHosted($uid) && self::mayObserve($user) ? $uid : '';
    }

    /**
     * Le panel où cette personne ouvre une fiche : le sien pour un client hébergé, celui de l'administration pour le
     * Support, même si c'est un client qui déclenche l'envoi. Sans personne, celui de la requête.
     */
    public static function idFor(?Authenticatable $user = null): ?string
    {
        if ($user !== null && self::panel() !== null && HostedClients::uidFor($user) !== null) {
            return self::id();
        }

        return $user !== null && self::isCurrent() && (string) auth()->id() !== (string) $user->getAuthIdentifier()
            ? Filament::getDefaultPanel()->getId()
            : Filament::getCurrentOrDefaultPanel()?->getId();
    }
}
