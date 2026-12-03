{{--
    Location control props:
      - variant: 'gate' — the home page's empty state; 'inline' — under a location line.
      - tone: 'default' or 'on-dark' — whether the surface behind is the dark hero.
      - actionLabel: The device button's label; the default is the plain "Use my location".
--}}
@props(['variant' => 'gate', 'tone' => 'default', 'actionLabel' => null])

@php
    $onDark = $tone === 'on-dark';
@endphp

{{--
    The location picker every browse surface shares (D352, D360): a device
    fix reduced to a cell in the browser, or a typed city the server resolves
    to one. Both actions live on the HasGuestLocation trait, so the including
    component only needs to use it. A member with a home area never needs
    this: searchOrigin() already stands in their area.
--}}
<div x-data="{ showCityInput: false }">
    <div class="{{ $variant === 'gate' ? 'flex flex-col items-center gap-3' : 'flex flex-wrap items-center gap-2' }}">
        <button type="button"
                wire:click="locateMe"
                x-on:click="loading = true"
                @class([
                    'inline-flex items-center transition-colors text-sm font-semibold',
                    'px-6 py-3 bg-primary text-on-primary rounded-xl hover:bg-primary-container hover:text-on-primary-container shadow-md' => $variant === 'gate',
                    'px-3 py-1.5 rounded-full' => $variant === 'inline' && ! $onDark,
                    'bg-surface-container text-on-surface-variant hover:bg-surface-container-high' => $variant === 'inline' && ! $onDark,
                    'px-4 py-2 rounded-full bg-on-primary/15 hover:bg-on-primary/25 border border-on-primary/20 text-on-primary' => $variant === 'inline' && $onDark,
                ])">
            <span class="material-symbols-outlined mr-2 text-lg" aria-hidden="true">my_location</span>
            {{ $actionLabel ?? __('location.action_use_my_location') }}
        </button>

        <button type="button"
                x-on:click="showCityInput = !showCityInput"
                @class([
                    'text-sm font-medium hover:underline focus:outline-hidden focus:underline',
                    'text-primary' => ! $onDark,
                    'text-on-primary/80 hover:text-on-primary' => $onDark,
                ])
                x-bind:aria-expanded="showCityInput ? 'true' : 'false'">
            {{ __('location.field_or_enter_your_city') }}
        </button>
    </div>

    {{-- Typed city: one lookup per submit, registry first (never per keystroke) --}}
    <div x-show="showCityInput"
         x-transition
         x-cloak
         @class([
             'mt-4 max-w-sm mx-auto' => $variant === 'gate',
             'mt-2 w-full max-w-sm' => $variant === 'inline',
         ])>
        <form wire:submit.prevent="searchCity" class="flex gap-2">
            <div class="flex-1 relative">
                <input type="text"
                       wire:model="cityQuery"
                       placeholder="{{ __('location.field_enter_your_city') }}"
                       @class([
                           'w-full px-4 py-2.5 rounded-xl border text-sm placeholder:text-on-surface-variant focus:outline-hidden focus:ring-2 focus:ring-primary focus:border-transparent',
                           'border-outline bg-surface-container-low text-on-surface' => ! $onDark,
                           'bg-on-primary/10 border-on-primary/20 text-on-primary placeholder:text-on-primary/50 focus:bg-on-primary/20 focus:border-on-primary/40' => $onDark,
                       ])
                       aria-label="{{ __('location.field_city_name') }}" />
            </div>
            <button type="submit"
                    @class([
                        'inline-flex items-center justify-center px-4 py-2.5 rounded-xl font-semibold transition-colors text-sm',
                        'bg-secondary-container text-on-secondary-container hover:bg-secondary' => ! $onDark,
                        'bg-on-primary/20 hover:bg-on-primary/30 rounded-full text-on-primary' => $onDark,
                    ])
                    aria-label="{{ __('discovery.action_search') }}">
                <span class="material-symbols-outlined text-lg" aria-hidden="true">search</span>
            </button>
        </form>
        @error('cityQuery')
            <p class="text-sm {{ $onDark ? 'text-on-primary' : 'text-error' }} mt-1">{{ $message }}</p>
        @enderror
    </div>
</div>
