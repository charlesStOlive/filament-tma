<?php

namespace CharlesStOlive\FilamentTma\Filament\Resources\Tickets\Pages;

use CharlesStOlive\FilamentTma\Enums\SyncStatus;
use CharlesStOlive\FilamentTma\Filament\Actions\MoveAction;
use CharlesStOlive\FilamentTma\Filament\Actions\NotificationActions;
use CharlesStOlive\FilamentTma\Filament\Concerns\HasComposer;
use CharlesStOlive\FilamentTma\Filament\Concerns\HasInfoPane;
use CharlesStOlive\FilamentTma\Filament\Concerns\HasNotes;
use CharlesStOlive\FilamentTma\Filament\Resources\Tickets\Schemas\TicketInfolist;
use CharlesStOlive\FilamentTma\Filament\Resources\Tickets\TicketResource;
use CharlesStOlive\FilamentTma\Jobs\PushToInstance;
use CharlesStOlive\FilamentTma\Models\Ticket;
use CharlesStOlive\FilamentTma\Support\ClientLinks;
use CharlesStOlive\FilamentTma\Support\Terms;
use CharlesStOlive\FilamentTma\Support\TmaGate;
use CharlesStOlive\FilamentTma\Support\Viewpoint;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Component;

/**
 * La fiche d'un ticket : l'historique (la demande, puis les échanges) et, dessous, le nouveau message (`HasComposer`,
 * avec les réponses de la partie qu'on attend) ; à droite, le suivi, le temps passé et les notes (`HasInfoPane`). En
 * tête, les passages possibles maintenant pour l'utilisateur. Les notes et la modification d'un message s'ouvrent en
 * fenêtres (`HasNotes`).
 */
class ViewTicket extends ViewRecord
{
    use HasComposer;
    use HasInfoPane;
    use HasNotes;

    protected static string $resource = TicketResource::class;

    /** Le temps passé en tête dans le maître ; chez le client, il ferme le volet. */
    protected function sideComponents(Component $time): array
    {
        return Viewpoint::isSupport() ? [$time, ...TicketInfolist::side()] : [...TicketInfolist::side(), $time];
    }

    public function getTitle(): string
    {
        return $this->getRecord()->number.' — '.$this->getRecord()->title;
    }

    protected function getHeaderActions(): array
    {
        return [
            ...MoveAction::all(),
            NotificationActions::remind(),
            TicketResource::copyClientLinkAction()->iconButton(),
            ActionGroup::make([
                EditAction::make(),
                $this->openAtClientAction(),
                $this->resyncAction(),
            ]),
        ];
    }

    /** Maître : « Ouvrir chez EDM » — la fiche du ticket dans son application cliente, dans un nouvel onglet. */
    protected function openAtClientAction(): Action
    {
        return Action::make('openAtClient')
            ->label(fn (Ticket $record): string => __('filament-tma::tickets.client_link.open', ['client' => Terms::clientOrInstance($record->source_instance_uid)]))
            ->icon('heroicon-m-arrow-top-right-on-square')
            ->url(fn (Ticket $record): ?string => ClientLinks::ticket($record), shouldOpenInNewTab: true)
            ->visible(fn (Ticket $record): bool => ClientLinks::ticket($record) !== null);
    }

    /** Maître : renvoyer un ticket du Support à son application (après une erreur, ou par précaution). */
    protected function resyncAction(): Action
    {
        return Action::make('resync')
            ->label(__('filament-tma::common.resend_to_application'))
            ->icon('heroicon-m-arrow-path')
            ->visible(fn (Ticket $record): bool => Viewpoint::isSupport()
                && $record->hasRemoteCopy()
                && TmaGate::allows(auth()->user(), TmaGate::SYNC, $record))
            ->action(function (Ticket $record): void {
                $record->forceFill(['sync_status' => SyncStatus::Pending])->saveQuietly();
                rescue(function () use ($record): void {
                    PushToInstance::dispatch($record);
                });

                $record->refresh();
                Notification::make()
                    ->{$record->sync_status === SyncStatus::Error ? 'danger' : 'success'}()
                    ->title($record->sync_status === SyncStatus::Error ? $record->last_sync_error : __('filament-tma::common.send_requested'))
                    ->send();
            });
    }
}
