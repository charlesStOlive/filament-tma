<?php

namespace CharlesStOlive\FilamentTma\Support;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Qui regarde : le Support, ou un client, et lequel. C'est ce qui décide des écrans, des actions proposées et des mots.
 *
 * À ne pas confondre avec `Tma::isMaster()`, qui dit où sont les données (qui fait autorité, qui envoie, qui reçoit).
 * Les deux vont ensemble tant que chaque client a son application ; ils se séparent pour un client hébergé (docs/
 * ESPACE-EXT.md) : ses utilisateurs regardent en clients, dans le maître.
 *
 * - Dans une application cliente : toujours le client.
 * - Dans le maître : le Support, sauf pour un utilisateur d'un client hébergé (`resolveHostedUsing()`).
 *
 * Un écran (`src/Filament`, les vues) demande `Viewpoint`, jamais `Tma::isMaster()`, sauf pour lire des données rangées
 * autrement dans le maître. Le workflow, lui, suit son `Context`, qui prend le point de vue de son utilisateur.
 */
final class Viewpoint
{
    /** @var (Closure(Authenticatable): ?string)|null l'identifiant du client hébergé d'un utilisateur, null s'il n'en a pas */
    private static ?Closure $hosted = null;

    /** @param  (Closure(Authenticatable): ?string)|null  $resolver */
    public static function resolveHostedUsing(?Closure $resolver): void
    {
        self::$hosted = $resolver;
    }

    /** Le Support regarde. Sans utilisateur donné, celui de la requête ; sans personne (file, planificateur), le Support. */
    public static function isSupport(?Authenticatable $user = null): bool
    {
        return Tma::isMaster() && self::hostedUid($user) === null;
    }

    public static function isClient(?Authenticatable $user = null): bool
    {
        return ! self::isSupport($user);
    }

    /** Au nom de quelle installation on regarde et on agit : celle-ci, ou le client hébergé. */
    public static function instanceUid(?Authenticatable $user = null): string
    {
        return self::hostedUid($user) ?? Tma::instanceUid();
    }

    /** Un client qui peut s'adresser au Support : toujours, s'il est hébergé chez lui. */
    public static function serviceDeskAvailable(?Authenticatable $user = null): bool
    {
        return self::hostedUid($user) !== null || Tma::serviceDeskAvailable();
    }

    /** Le client hébergé de cette personne ; null dans une application cliente, et pour le Support. */
    public static function hostedUid(?Authenticatable $user = null): ?string
    {
        $user ??= auth()->user();

        return $user === null || self::$hosted === null || ! Tma::isMaster() ? null : (self::$hosted)($user);
    }
}
