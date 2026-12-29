@props(['clients' => [], 'current' => null])

{{-- Le panel d'un client hébergé, vu par un administrateur du Support : lequel, et en changer. --}}
<div class="fi-tma-observing" role="status">
    <p>
        @if ($clients === [])
            {{ __('filament-tma::instances.hosted.observe.none') }}
        @elseif ($current === null)
            {{ __('filament-tma::instances.hosted.observe.choose') }}
        @else
            {{ __('filament-tma::instances.hosted.observe.watching', ['name' => $clients[$current] ?? $current]) }}
        @endif
    </p>

    @if ($clients !== [])
        <form method="POST" action="{{ route('filament-tma.hosted.observe') }}">
            @csrf
            <x-filament::input.wrapper>
                <x-filament::input.select name="client" aria-label="{{ __('filament-tma::instances.hosted.observe.client') }}">
                    @foreach ($clients as $uid => $name)
                        <option value="{{ $uid }}" @selected($uid === $current)>{{ $name }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
            <x-filament::button type="submit" color="gray" size="sm">{{ __('filament-tma::instances.hosted.observe.show') }}</x-filament::button>
        </form>
    @endif
</div>
