{{--
    La dernière ligne de « Ma journée » (`Filament\Pages\MyDay`, `contentFooter`) : le temps saisi ce jour-là, et à côté
    celui du mois. `$columns` vient du tableau (une colonne de plus pour les boutons des lignes).
--}}
<td colspan="{{ count($columns) + 1 }}" class="fi-ta-cell" style="padding: 0.75rem 1rem; text-align: end;">
    <span style="color: var(--gray-500);">{{ __('filament-tma::day.day_total') }}</span>
    <strong style="margin-inline-start: 0.25rem;">{{ $totals['day'] }}</strong>
    <span style="color: var(--gray-400); margin-inline: 0.75rem;">·</span>
    <span style="color: var(--gray-500);">{{ $totals['month_label'] }}</span>
    <strong style="margin-inline-start: 0.25rem;">{{ $totals['month'] }}</strong>
</td>
