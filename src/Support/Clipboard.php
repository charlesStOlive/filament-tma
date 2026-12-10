<?php

namespace CharlesStOlive\FilamentTma\Support;

use Illuminate\Support\Js;

/**
 * Le clic d'un bouton qui copie un texte dans le presse-papiers (`Action::alpineClickHandler()`) : le texte est mis dans
 * la page au rendu, sans appel au serveur, car le navigateur n'accepte la copie que pendant le clic. Une notification
 * dit que c'est fait ; si le navigateur refuse (ou n'a pas de presse-papiers : page hors HTTPS), elle montre le texte,
 * à copier à la main.
 *
 * Alpine évalue le clic comme une expression (`résultat = …`) : pas de `try { }`, une seule chaîne de promesses.
 */
final class Clipboard
{
    public static function js(string $text, string $copied): string
    {
        $value = Js::from($text);
        $done = Js::from($copied);
        $failed = Js::from(__('filament-tma::common.copy_failed'));

        return <<<JS
            (window.navigator.clipboard?.writeText({$value}) ?? Promise.reject())
                .then(() => new FilamentNotification().title({$done}).body({$value}).success().send())
                .catch(() => new FilamentNotification().title({$failed}).body({$value}).danger().persistent().send())
            JS;
    }
}
