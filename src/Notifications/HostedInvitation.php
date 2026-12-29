<?php

namespace CharlesStOlive\FilamentTma\Notifications;

use CharlesStOlive\FilamentTma\Support\HostedClients;
use CharlesStOlive\FilamentTma\Support\HostedPanel;
use CharlesStOlive\FilamentTma\Support\MailBrand;
use CharlesStOlive\FilamentTma\Support\Terms;
use Filament\Facades\Filament;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * L'invitation d'une personne d'un client hébergé (docs/ESPACE-EXT.md) : ce qu'est l'espace, un lien pour choisir son mot de
 * passe, et comment elle s'y connectera ensuite. Le lien est celui du mot de passe oublié : il ne sert qu'une fois, et
 * expire (`auth.passwords.*.expire`) ; la page de connexion en donne un autre.
 */
class HostedInvitation extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(private readonly string $token) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(Authenticatable&CanResetPassword $notifiable): MailMessage
    {
        $panel = Filament::getPanel(HostedPanel::id());
        $client = Terms::clientOrInstance((string) HostedClients::uidFor($notifiable));
        $app = MailBrand::name();

        return (new MailMessage)
            ->subject(__('filament-tma::instances.hosted.invitation.subject', ['app' => $app]))
            ->view(['filament-tma::mail.invitation', 'filament-tma::mail.invitation-text'], [
                // Rien à régler avant d'être entré.
                'brand' => [...MailBrand::for('ticket', $notifiable), 'preferences' => null],
                'kicker' => __('filament-tma::instances.hosted.invitation.kicker', ['client' => $client]),
                'heading' => __('filament-tma::instances.hosted.invitation.heading', ['name' => $notifiable->name]),
                'preheader' => __('filament-tma::instances.hosted.invitation.preheader'),
                'intro' => __('filament-tma::instances.hosted.invitation.intro', ['app' => $app, 'client' => $client]),
                'url' => $panel->getResetPasswordUrl($this->token, $notifiable),
                'loginUrl' => $panel->getLoginUrl(),
                'expires' => (int) config('auth.passwords.'.($panel->getAuthPasswordBroker() ?? config('auth.defaults.passwords')).'.expire', 60),
                'email' => $notifiable->getEmailForPasswordReset(),
                'reason' => __('filament-tma::instances.hosted.invitation.reason', ['app' => $app]),
            ]);
    }
}
