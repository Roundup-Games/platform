@props([])

<div id="nearby-sessions"
     x-data="{
         loading: false,
         hasLocation: {{ $this->searchOrigin() !== null ? 'true' : 'false' }},
     }"
     x-on:guest-location-updated.window="hasLocation = true; loading = false; $wire.$refresh()"
     class="w-full">

    {{-- Location gate: only without any location — a member with a home
         area stands in it already (searchOrigin()) and never sees this --}}
    @unless($this->searchOrigin() !== null)
        @include('livewire.components.partials.location-gate')
    @else

        {{-- Session cards --}}
        @php $sessions = $this->getSessions(); @endphp

        @if($sessions->isNotEmpty())
            <div class="space-y-4">
                @if($usingFallbackRadius)
                    <p class="text-sm text-on-surface-variant mb-2">
                        <span class="material-symbols-outlined text-sm align-middle mr-1" aria-hidden="true">info</span>
                        {{ __('campaigns.content_no_sessions_found_within_radius', [
                            'radius' => (int) $radius,
                            'fallback' => (int) $fallbackRadius,
                        ]) }}
                    </p>
                @endif

                <div class="grid gap-4 sm:grid-cols-2">
                    @foreach($sessions as $item)
                        @include('livewire.components.partials.session-card', [
                            'entity' => $item->entity,
                            'gameSystem' => $item->game_system,
                            'distanceKm' => $item->distance_km,
                            'participantCount' => $item->participant_count,
                            'type' => $item->type,
                        ])
                    @endforeach
                </div>
            </div>
        @else
            {{-- Empty state: organizer recruitment CTA --}}
            <div class="text-center py-12 px-4">
                <div class="inline-flex items-center justify-center w-16 h-16 rounded-full bg-primary-container mb-4">
                    <span class="material-symbols-outlined text-on-primary-container text-3xl" aria-hidden="true">group_add</span>
                </div>
                <h3 class="text-lg font-heading font-semibold text-on-surface mb-2">
                    {{ __('campaigns.content_no_sessions_near_you_yet') }}
                </h3>
                <p class="text-on-surface-variant max-w-md mx-auto mb-6">
                    {{ __('campaigns.content_be_the_first_to_bring') }}
                </p>
                <div class="flex flex-wrap justify-center gap-3">
                    @auth
                        <a href="{{ route('games.create') }}" wire:navigate
                           class="inline-flex items-center px-5 py-2.5 bg-primary text-on-primary rounded-xl font-semibold hover:bg-primary-container transition-colors text-sm">
                            <span class="material-symbols-outlined mr-2 text-lg" aria-hidden="true">add_circle</span>
                            {{ __('campaigns.content_host_a_session') }}
                        </a>
                    @else
                        <a href="{{ route('login') }}" wire:navigate
                           class="inline-flex items-center px-5 py-2.5 bg-primary text-on-primary rounded-xl font-semibold hover:bg-primary-container transition-colors text-sm">
                            <span class="material-symbols-outlined mr-2 text-lg" aria-hidden="true">person_add</span>
                            {{ __('auth.content_sign_up_to_host') }}
                        </a>
                    @endauth
                    @php $origin = $this->searchOrigin(); @endphp
                    @if($origin !== null && $origin['source'] === 'home')
                        {{-- Standing in the member's home area: the area itself is changed in the profile --}}
                        <a href="{{ route('profile.edit', ['locale' => app()->getLocale()]) }}" wire:navigate
                           class="inline-flex items-center px-5 py-2.5 bg-surface-container text-on-surface rounded-xl font-semibold hover:bg-surface-container-high transition-colors text-sm">
                            <span class="material-symbols-outlined mr-2 text-lg" aria-hidden="true">edit_location</span>
                            {{ __('location.action_change_your_area') }}
                        </a>
                    @else
                        {{-- A browse cell: forget it and choose again --}}
                        <button wire:click="clearGuestLocation"
                                class="inline-flex items-center px-5 py-2.5 bg-surface-container text-on-surface rounded-xl font-semibold hover:bg-surface-container-high transition-colors text-sm">
                            <span class="material-symbols-outlined mr-2 text-lg" aria-hidden="true">edit_location</span>
                            {{ __('location.action_change_location') }}
                        </button>
                    @endif
                </div>
            </div>
        @endif
    @endunless
</div>
