{{--
    The location control of the inline edit modals (GamesPage, CampaignsPage),
    shared by both pages. A search never creates anything: the geocoder's
    candidates are held server-side, and the place is created only when the
    edit is saved (M086/S05-T04, D358).
--}}
@error('edit_location_id') <p class="mb-2 text-xs text-error">{{ $message }}</p> @enderror

@if($edit_location_id || $edit_candidate_key)
    {{-- Chosen: a stored venue, or a place that is created when the edit saves --}}
    <div class="flex items-center gap-2 p-2.5 rounded-lg bg-surface-container-high">
        <span class="material-symbols-outlined text-lg text-primary" style="font-variation-settings: 'FILL' 1" aria-hidden="true">{{ $edit_location_id ? 'pin_drop' : 'add_location' }}</span>
        <div class="flex-1 min-w-0">
            <div class="text-sm font-medium text-on-surface truncate">{{ $edit_location_name }}</div>
            @if($edit_location_city || $edit_location_address)
                <div class="text-xs text-on-surface-variant truncate">{{ implode(', ', array_filter([$edit_location_city, $edit_location_address], fn (string $part): bool => $part !== '')) }}</div>
            @endif
            @if($edit_candidate_key)
                <span class="inline-flex items-center mt-1 px-2 py-0.5 rounded-full text-[10px] font-medium bg-tertiary-container/40 text-on-tertiary-container">
                    {{ __('location.content_place_created_on_save') }}
                </span>
            @endif
        </div>
        <button type="button" wire:click="editClearLocation"
                class="p-1 rounded-sm hover:bg-surface-container-high/80 text-on-surface-variant hover:text-error transition-colors"
                aria-label="{{ __('common.action_remove') }}">
            <span class="material-symbols-outlined text-base" aria-hidden="true">close</span>
        </button>
    </div>
@else
    {{-- Mode tabs: reuse a stored venue, or add a place that does not exist yet --}}
    <div class="flex gap-1 mb-2">
        <button type="button" wire:click="editSetAddressMode('venue')"
                aria-pressed="{{ $edit_address_mode === 'venue' ? 'true' : 'false' }}"
                class="px-3 py-1 text-xs font-medium rounded-lg transition-colors {{ $edit_address_mode === 'venue' ? 'bg-secondary/20 text-secondary' : 'text-on-surface-variant hover:bg-surface-container-high' }}">
            <span class="material-symbols-outlined text-xs align-middle mr-0.5" aria-hidden="true">store</span>
            {{ __('common.content_venue') }}
        </button>
        <button type="button" wire:click="editSetAddressMode('address')"
                aria-pressed="{{ $edit_address_mode === 'address' ? 'true' : 'false' }}"
                class="px-3 py-1 text-xs font-medium rounded-lg transition-colors {{ $edit_address_mode === 'address' ? 'bg-secondary/20 text-secondary' : 'text-on-surface-variant hover:bg-surface-container-high' }}">
            <span class="material-symbols-outlined text-xs align-middle mr-0.5" aria-hidden="true">add_location</span>
            {{ __('location.action_add_place') }}
        </button>
    </div>

    @if($edit_address_mode === 'venue')
        {{-- Venue search: the stored venues the host may reuse --}}
        <div class="flex gap-2">
            <input type="text" wire:model="edit_venue_query" placeholder="{{ __('venues.placeholder_search_venues') }}"
                   class="flex-1 rounded-lg bg-surface-container-high border border-transparent text-on-surface text-sm placeholder:text-on-surface-variant focus:border-secondary/20 focus:ring-1 focus:ring-secondary/20 transition-colors"
                   wire:keydown.enter.prevent="editSearchVenues" />
            <button type="button" wire:click="editSearchVenues"
                    class="px-3 py-1.5 bg-secondary/10 text-secondary rounded-lg text-sm font-medium hover:bg-secondary/20 transition-colors"
                    aria-label="{{ __('venues.action_search_venues') }}">
                <span class="material-symbols-outlined text-sm align-middle" aria-hidden="true">search</span>
            </button>
        </div>
        @if($edit_venue_searched && count($edit_venue_results) > 0)
            <div class="mt-2 max-h-36 overflow-y-auto rounded-lg border border-outline-variant/30 divide-y divide-outline-variant/20">
                @foreach($edit_venue_results as $v)
                    <button type="button" wire:click="editSelectVenue('{{ $v['id'] }}')"
                            class="w-full text-left px-3 py-2 hover:bg-surface-container-high transition-colors">
                        <div class="text-sm font-medium text-on-surface truncate">{{ $v['name'] }}</div>
                        <div class="text-xs text-on-surface-variant truncate">{{ $v['city'] ?? '' }}{{ ($v['address'] ?? '') ? ', ' . $v['address'] : '' }}</div>
                    </button>
                @endforeach
            </div>
        @elseif($edit_venue_searched)
            <p class="mt-1 text-xs text-on-surface-variant">{{ __('venues.content_no_venues_found_edit') }}</p>
        @endif
    @else
        {{-- Add a place. ONE geocoder search; choosing a candidate keeps only its
             server-held key, and a search that finds nothing is never a dead end. --}}
        <div class="space-y-2">
            <input type="text" wire:model="edit_place_name" placeholder="{{ __('location.placeholder_place_name') }} *"
                   class="w-full rounded-lg bg-surface-container-high border border-transparent text-on-surface text-sm placeholder:text-on-surface-variant focus:border-secondary/20 focus:ring-1 focus:ring-secondary/20 transition-colors"
                   wire:keydown.enter.prevent="editSearchPlace" />
            @error('edit_place_name') <p class="text-xs text-error">{{ $message }}</p> @enderror
            <input type="text" wire:model="edit_place_address" placeholder="{{ __('location.placeholder_street_address_neighborhood') }}"
                   class="w-full rounded-lg bg-surface-container-high border border-transparent text-on-surface text-sm placeholder:text-on-surface-variant focus:border-secondary/20 focus:ring-1 focus:ring-secondary/20 transition-colors" />
            @error('edit_place_address') <p class="text-xs text-error">{{ $message }}</p> @enderror
            <input type="text" wire:model="edit_place_city" placeholder="{{ __('location.placeholder_place_city') }}"
                   class="w-full rounded-lg bg-surface-container-high border border-transparent text-on-surface text-sm placeholder:text-on-surface-variant focus:border-secondary/20 focus:ring-1 focus:ring-secondary/20 transition-colors"
                   wire:keydown.enter.prevent="editSearchPlace" />
            @error('edit_place_city') <p class="text-xs text-error">{{ $message }}</p> @enderror
            <button type="button" wire:click="editSearchPlace"
                    class="px-3 py-1.5 bg-primary text-on-primary rounded-lg text-sm font-medium hover:brightness-110 active:scale-95 transition-all">
                <span wire:loading.remove wire:target="editSearchPlace">{{ __('location.action_search') }}</span>
                <span wire:loading wire:target="editSearchPlace">{{ __('common.content_searching') }}</span>
            </button>

            @if($edit_place_searched)
                <div role="group" aria-label="{{ __('location.content_place_candidates') }}" class="max-h-36 overflow-y-auto rounded-lg border border-outline-variant/30 divide-y divide-outline-variant/20">
                    @forelse($edit_place_candidates as $index => $candidate)
                        <button type="button" wire:click="editChoosePlace({{ $index }})"
                                class="w-full text-left px-3 py-2 hover:bg-surface-container-high transition-colors">
                            <div class="text-sm font-medium text-on-surface truncate">{{ $candidate['name'] }}</div>
                            <div class="text-xs text-on-surface-variant truncate">{{ $candidate['display_name'] }}</div>
                        </button>
                    @empty
                        <p class="px-3 py-2 text-xs text-on-surface-variant">{{ __('location.content_no_place_matches') }}</p>
                    @endforelse
                </div>
                {{-- A search is never a dead end: the typed text becomes the place --}}
                <button type="button" wire:click="editUseTypedPlace"
                        class="w-full text-left px-3 py-2 rounded-lg border border-dashed border-on-surface-variant/30 hover:bg-surface-container-high transition-colors">
                    <div class="text-sm font-medium text-on-surface">{{ __('location.action_use_name_as_entered', ['name' => $edit_place_name]) }}</div>
                    <div class="text-xs text-on-surface-variant mt-0.5">{{ __('location.hint_place_typed_fallback') }}</div>
                </button>
            @endif
        </div>
    @endif
@endif

{{-- Instructions --}}
@if($edit_location_id || $edit_candidate_key)
    <input type="text" wire:model="edit_location_instructions" placeholder="{{ __('venues.placeholder_instructions') }}"
           class="mt-2 w-full rounded-lg bg-surface-container-high border border-transparent text-on-surface text-sm placeholder:text-on-surface-variant focus:border-secondary/20 focus:ring-1 focus:ring-secondary/20 transition-colors" />
@endif
