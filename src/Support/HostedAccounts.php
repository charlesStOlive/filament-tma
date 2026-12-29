<?php

namespace CharlesStOlive\FilamentTma\Support;

use CharlesStOlive\FilamentTma\Models\HostedUser;
use CharlesStOlive\FilamentTma\Models\Instance;
use Filament\Auth\MultiFactor\Email\Contracts\HasEmailAuthentication;
use Filament\Auth\Notifications\ResetPassword;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Les comptes des personnes d'un client hébergé, créés sur sa fiche : toujours un compte neuf, avec le rôle des clients
 * (`hosted.role`) et lui seul. Un compte existant n'est jamais relié : il pourrait être interne.
 */
final class HostedAccounts
{
    /** Le panel et le rôle des clients existent dans cette application. */
    public static function ready(): bool
    {
        return HostedPanel::panel() !== null && filled(config('filament-tma.hosted.role'));
    }

    public static function create(Instance $instance, string $name, string $email): HostedUser
    {
        if (! $instance->is_hosted || ! self::ready()) {
            throw ValidationException::withMessages(['email' => __('filament-tma::instances.hosted.accounts.not_ready')]);
        }

        $users = Tma::userModel();

        if ($users::query()->where('email', $email)->exists()) {
            throw ValidationException::withMessages(['email' => __('filament-tma::instances.hosted.accounts.email_taken')]);
        }

        return DB::transaction(function () use ($instance, $name, $email, $users): HostedUser {
            $user = new $users;
            $user->forceFill([
                'name' => $name,
                'email' => $email,
                'password' => Hash::make(Str::random(64)),
                // Son adresse sert à choisir son mot de passe, puis à chaque connexion : le code de la double authentification.
                ...($user instanceof HasEmailAuthentication ? ['has_email_authentication' => true] : []),
            ])->save();
            $user->assignRole((string) config('filament-tma.hosted.role'));

            return HostedUser::query()->create(['instance_id' => $instance->getKey(), 'user_id' => $user->getAuthIdentifier()]);
        });
    }

    /** Envoie le lien pour choisir son mot de passe dans le panel des clients ; faux si un lien vient de partir. */
    public static function sendPasswordLink(Authenticatable&CanResetPassword $user): bool
    {
        $status = Password::broker(HostedPanel::panel()->getAuthPasswordBroker())->sendResetLink(
            ['email' => $user->getEmailForPasswordReset()],
            function (CanResetPassword $user, string $token): void {
                $notification = app(ResetPassword::class, ['token' => $token]);
                $notification->url = Filament::getPanel(HostedPanel::id())->getResetPasswordUrl($token, $user);
                $user->notify($notification);
            },
        );

        return $status === Password::RESET_LINK_SENT;
    }
}
