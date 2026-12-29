<?php

namespace CharlesStOlive\FilamentTma\Models\Scopes;

use CharlesStOlive\FilamentTma\Support\HostedClients;
use CharlesStOlive\FilamentTma\Support\Tma;
use CharlesStOlive\FilamentTma\Support\Viewpoint;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Le cloisonnement des clients hébergés, posé sur les modèles pour qu'un nouvel écran soit protégé d'office
 * (`Concerns\BelongsToClient`) :
 *
 * - une personne d'un client hébergé ne lit que ce qui est à lui, et rien si elle n'a pas de client ;
 * - le Support ne lit pas ce qu'un client hébergé n'a pas encore transmis, comme il ne le lit pas chez les autres.
 *
 * Sans utilisateur (file, planificateur, commandes) et dans une application cliente, il ne filtre rien.
 */
final class ClientScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        if (! Tma::isMaster() || auth()->user() === null) {
            return;
        }

        $uid = Viewpoint::hostedUid();

        if ($uid !== null) {
            $model->limitToClient($builder, $uid);
        } elseif (($hosted = HostedClients::uids()) !== []) {
            $model->hideFromSupport($builder, $hosted);
        }
    }
}
