{{--
    Location control props:
      - variant: 'discovery' — under the filter chips; 'directory' — on the venue directory's dark hero.
--}}
@props(['variant' => 'discovery'])

@php
    $onDark = $variant === 'directory';
    $name = $this->guestLocationName();
    $origin = $this->searchOrigin();
    $area = Auth::user()?->homeCity?->city;
    /** Whether the visitor holds a browse cell (the thing "Clear" forgets; a home area is not a browse cell). */
    $hasCell = $origin !== null && $origin['source'] !== 'home';
@endphp

{{--
    Where the visitor stands, named — never as coordinates. A typed city is
    its name; a device cell is only "Near you" (the platform knows nothing
    finer about it and looks nothing up); a member without a browse cell
    stands in their home area (D351). The control is a real action: it opens
    the shared picker. Members with an area reach the area itself through
    the profile, where the area block lives.
--}}
<div x-data="{ showPicker: false }">
<div class="flex flex-wrap items-center gap-x-2 gap-y-1 text-sm {{ $onDark ? 'text-on-primary/90' : 'text-on-surface-variant' }}">
    <span class="material-symbols-outlined text-base" aria-hidden="true">location_on</span>

    @if($origin === null)
        <button type="button"
                x-on:click="showPicker = !showPicker"
                x-bind:aria-expanded="showPicker ? 'true' : 'false'"
                class="hover:underline font-medium cursor-pointer {{ $onDark ? 'text-on-primary' : 'text-primary' }}">
            {{ __('location.action_set_your_location') }}
        </button>
    @else
        @if($name)
            <span>{{ $name }}</span>
        @elseif($origin['source'] === 'browser')
            <span>{{ __('location.content_near_you') }}</span>
        @elseif($area)
            <a href="{{ route('profile.edit', ['locale' => app()->getLocale()]) }}"
               wire:navigate
               class="hover:underline {{ $onDark ? '' : 'text-primary' }}">
                {{ __('location.content_your_area', ['area' => $area]) }}
            </a>
        @endif

        <button type="button"
                x-on:click="showPicker = !showPicker"
                x-bind:aria-expanded="showPicker ? 'true' : 'false'"
                class="hover:underline text-xs font-medium py-1 px-1 cursor-pointer {{ $onDark ? 'text-on-primary/80 hover:text-on-primary' : 'text-primary' }}">
            {{ __('common.action_change') }}
        </button>

        @if($hasCell)
            <button type="button"
                    wire:click="clearLocation"
                    class="hover:underline text-xs py-1 px-1 {{ $onDark ? 'text-on-primary/80 hover:text-on-primary' : 'text-on-surface-variant hover:text-on-surface' }}">
                {{ __('venues.action_directory_clear_location') }}
            </button>
        @endif
    @endif
</div>

<div x-show="showPicker" x-transition x-cloak @class(['mt-2' => ! $onDark, 'mt-3' => $onDark])>
    @include('livewire.components.partials.location-picker', ['variant' => 'inline', 'tone' => $onDark ? 'on-dark' : 'default'])
</div>
</div>
