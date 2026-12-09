<?php

namespace CharlesStOlive\FilamentTma\Support;

use Illuminate\Support\Js;

/**
 * Le clic d'un bouton qui copie un texte dans le presse-papiers (`Action::alpineClickHandler()`) : le texte est mis dans
 * la page au rendu, sans appel au serveur, car le navigateur n'accepte la copie que pendant le clic. Une notification
 * dit que c'est fait ; si le navigateur refuse, elle montre le texte, à copier à la main.
 */
final class Clipboard
{
    public static function js(string $text, string $copied): string
    {
        $value = Js::from($text);
        $done = Js::from($copied);
        $failed = Js::from(__('filament-tma::common.copy_failed'));

        return <<<JS
            try {
                await window.navigator.clipboard.writeText({$value})
                new FilamentNotification().title({$done}).body({$value}).success().send()
            } catch (error) {
                new FilamentNotification().title({$failed}).body({$value}).danger().persistent().send()
            }
            JS;
    }
}
