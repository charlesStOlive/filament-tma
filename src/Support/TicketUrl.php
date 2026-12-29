<?php

namespace CharlesStOlive\FilamentTma\Support;

use CharlesStOlive\FilamentTma\Filament\Resources\Tickets\TicketResource;
use CharlesStOlive\FilamentTma\Models\Ticket;
use Illuminate\Contracts\Auth\Authenticatable;

/** L'adresse de la fiche d'un ticket, aussi hors d'une requête Filament (e-mail, commande). */
final class TicketUrl
{
    /** Dans le panel de `$reader`, à qui l'adresse est destinée (`HostedPanel::idFor()`). */
    public static function view(Ticket $ticket, ?Authenticatable $reader = null): string
    {
        return TicketResource::getUrl('view', ['record' => $ticket], panel: HostedPanel::idFor($reader));
    }
}
