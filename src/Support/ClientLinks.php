<?php

namespace CharlesStOlive\FilamentTma\Support;

use CharlesStOlive\FilamentTma\Filament\Resources\Tickets\TicketResource;
use CharlesStOlive\FilamentTma\Models\Ticket;

/**
 * Maître : les liens vers le panneau d'une application cliente, à donner au client (« Copier le lien chez EDM »). Le
 * ticket n'y a pas le même id qu'ici : le lien le désigne par son ulid, que la fiche du client accepte aussi
 * (`TicketResource::resolveRecordRouteBinding()`). L'adresse du panneau : `Instance::panelUrl()` ;
 * pour un client hébergé, son panel d'ici (`HostedPanel`).
 *
 * Le pendant, côté client, des liens vers le maître : `MasterLinks`.
 */
final class ClientLinks
{
    /**
     * La fiche du ticket dans son application cliente ; null hors du maître, pour un brouillon (le client ne l'a pas
     * encore) ou sans application connue.
     */
    public static function ticket(Ticket $ticket): ?string
    {
        if (! Viewpoint::isSupport() || ! $ticket->isShared()) {
            return null;
        }

        $instance = $ticket->sourceInstance;

        if ($instance?->is_hosted) {
            return HostedPanel::panel() === null ? null : TicketResource::getUrl('view', ['record' => $ticket->ulid], panel: HostedPanel::id());
        }

        return $instance === null ? null : $instance->panelUrl().'/tma/tickets/'.$ticket->ulid;
    }
}
