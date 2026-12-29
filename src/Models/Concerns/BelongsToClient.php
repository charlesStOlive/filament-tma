<?php

namespace CharlesStOlive\FilamentTma\Models\Concerns;

use CharlesStOlive\FilamentTma\Models\ProjectTask;
use CharlesStOlive\FilamentTma\Models\Scopes\ClientScope;
use CharlesStOlive\FilamentTma\Models\Ticket;
use CharlesStOlive\FilamentTma\Support\Viewpoint;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Une donnée qui est à un client (`Scopes\ClientScope`) : une personne d'un client hébergé ne lit et n'écrit que celles du
 * sien ; qui regarde le panel d'un client n'écrit rien. D'office, ce qui est rattaché à un ticket ou à une tâche suit son
 * ticket ou sa tâche ; un modèle qui nomme lui-même son client redéfinit `clientColumn()`.
 */
trait BelongsToClient
{
    public static function bootBelongsToClient(): void
    {
        static::addGlobalScope(new ClientScope);
        static::saving(fn (Model $model) => $model->assertClientMayWrite());
        static::deleting(fn (Model $model) => $model->assertClientMayWrite());
    }

    /** La colonne de l'identifiant du client ; null pour ce qui suit son ticket ou sa tâche. */
    public function clientColumn(): ?string
    {
        return null;
    }

    public function limitToClient(Builder $query, string $uid): void
    {
        ($column = $this->clientColumn()) !== null
            ? $query->where($query->qualifyColumn($column), $uid)
            // Le ticket ou la tâche porte le même filtre.
            : $query->whereHasMorph('subject', [Ticket::class, ProjectTask::class]);
    }

    /** @param  array<int, string>  $hosted  les identifiants des clients hébergés */
    public function hideFromSupport(Builder $query, array $hosted): void {}

    public function assertClientMayWrite(): void
    {
        $uid = Viewpoint::hostedUid();

        if ($uid === null) {
            return;
        }

        $column = $this->clientColumn();

        if (! Viewpoint::mayWrite() || ($column !== null && $this->getAttribute($column) !== $uid)) {
            throw new AuthorizationException(__('filament-tma::instances.hosted.errors.read_only'));
        }
    }
}
