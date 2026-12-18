{{--
    Le calendrier de « Ma journée » (`Filament\Pages\MyDay`) : un clic sur l'icône ouvre celui du navigateur, un clic sur
    un jour le montre. Le champ de date est là, invisible sous l'icône : c'est lui qui place le calendrier.
--}}
<span
    x-data="{
        open() {
            this.$refs.day.value = $wire.day

            try {
                this.$refs.day.showPicker()
            } catch (error) {
                this.$refs.day.focus()
                this.$refs.day.click()
            }
        },
    }"
    style="position: relative; display: inline-flex;"
>
    <input
        x-ref="day"
        x-on:change="$el.value && $wire.showDay($el.value)"
        type="date"
        max="{{ $max }}"
        tabindex="-1"
        aria-label="{{ __('filament-tma::day.pick') }}"
        style="position: absolute; inset: 0; width: 100%; height: 100%; padding: 0; border: 0; opacity: 0; pointer-events: none;"
    />
    <x-filament::icon-button
        x-on:click="open()"
        icon="heroicon-m-calendar"
        color="gray"
        :label="__('filament-tma::day.pick')"
        :tooltip="__('filament-tma::day.pick')"
    />
</span>
