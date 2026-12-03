@props([])

{{--
    Location gate for the NearbySessions component: what a visitor without
    any location sees — a guest, or a member who has not set an area yet. A
    member with a home area never gets here (searchOrigin() stands in it).
    The two actions themselves are the shared location picker.
--}}
<div class="text-center py-10 px-4">

    {{-- Illustrative icon --}}
    <div class="inline-flex items-center justify-center w-16 h-16 rounded-full bg-primary-container mb-4">
        <span class="material-symbols-outlined text-on-primary-container text-3xl" aria-hidden="true">location_on</span>
    </div>

    <h3 class="text-xl font-heading font-semibold text-on-surface mb-2">
        {{-- GEO heading-hygiene: distinct key from the home page's H2
             section heading — the old shared key duplicated "What's
             happening near you?" across H2 and H3 on the homepage. --}}
        {{ __("discovery.content_location_gate_heading") }}
    </h3>
    <p class="text-on-surface-variant max-w-md mx-auto mb-6">
        {{ __('games.content_set_a_location_to_discover') }}
    </p>

    @include('livewire.components.partials.location-picker', [
        'variant' => 'gate',
        'actionLabel' => __('campaigns.content_show_me_sessions_near_me'),
    ])
</div>
