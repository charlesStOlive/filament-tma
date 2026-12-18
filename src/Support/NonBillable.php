<?php

namespace CharlesStOlive\FilamentTma\Support;

/**
 * Comment se dit le temps non facturable. C'est une option du ticket ou de la tâche (`Trackable::isNonBillable()`), qui
 * vaut pour tout son temps ; jamais son état. Le temps facturable ne se dit pas : c'est le cas courant.
 */
final class NonBillable
{
    /** La mention en couleur, dans un texte gris (HTML). */
    public static function mark(string $text): string
    {
        return '<span style="color: var(--warning-600);">'.e($text).'</span>';
    }

    /** Le temps d'une fiche : « 2 h (non facturable) », ou « 2 h ». */
    public static function time(string $time, bool $nonBillable): string
    {
        return $nonBillable ? __('filament-tma::common.time_not_billable', ['time' => $time]) : $time;
    }

    /** La part d'une somme : « dont 2 h non facturable », « non facturable » si c'est le tout, null sans aucune. */
    public static function share(int $nonBillable, int $total, ?string $unit = null): ?string
    {
        return match (true) {
            $nonBillable <= 0 => null,
            $nonBillable >= $total => __('filament-tma::common.not_billable_inline'),
            default => __('filament-tma::common.of_which_not_billable', ['time' => Duration::format($nonBillable, $unit)]),
        };
    }

    /** Une somme et sa part : « 1,75 j (dont 2 h non facturable) ». */
    public static function sum(int $total, int $nonBillable, ?string $unit = null): string
    {
        $share = self::share($nonBillable, $total, $unit);

        return Duration::format($total, $unit).($share !== null ? " ({$share})" : '');
    }
}
