@php
    /** @var \App\Dto\HomeArea|null $area */
    /** @var \App\Models\City|null $suggested */
    /** @var \App\Models\City|null $chosen */
    /** @var \Illuminate\Database\Eloquent\Collection<int, \App\Models\City> $hubs */
    /** @var \Illuminate\Database\Eloquent\Collection<int, \App\Models\City> $registryResults */

    $isOnboarding = $mode === \App\Livewire\Components\AreaPicker::MODE_ONBOARDING;
    $isPrompt = $mode === \App\Livewire\Components\AreaPicker::MODE_PROMPT;

    // While changing an area the old one stays on record; the choosing UI shows, not the confirmed card.
    $isActive = $area !== null && ! $editing;

    // No suggestion and nothing chosen: the list is what there is.
    $showList = ! $isActive && ($listOpen || $chosen !== null || $suggested === null);
    $registryOpen = mb_strlen(trim($search)) >= 2;

    $primaryButton = 'px-4 py-2.5 bg-primary text-on-primary rounded-xl shadow-md hover:brightness-110 active:scale-95 transition-all duration-150 text-sm font-medium font-heading tracking-tight';
    $secondaryButton = 'px-4 py-2.5 border border-outline-variant/30 text-on-surface-variant rounded-xl hover:bg-surface-container-low transition-colors text-sm font-medium';
    $input = 'w-full rounded-md bg-surface-container-high border border-transparent shadow-xs focus:border-secondary/20 focus:ring-1 focus:ring-secondary/20 text-on-surface placeholder:text-on-surface-variant';
    $option = 'w-full text-left px-3 py-2 rounded-lg text-sm hover:bg-surface-container-high focus:outline-hidden focus:bg-surface-container-high transition-colors';

    $hubLabel = fn (\App\Models\City $city): string => __('location.content_area_hub', ['city' => $city->displayName()]);
    $countryLabel = fn (?string $code): ?string => $code === null ? null : \App\Support\Country::label($code);
@endphp

<div>
    @if ($isPrompt)
        <h2 class="text-lg font-heading font-semibold text-on-surface mb-1">{{ __('location.heading_where_do_you_play') }}</h2>
    @endif

    <p class="text-sm text-on-surface-variant mb-4">{{ __('location.content_area_reason') }}</p>

    @if ($isActive)
        {{-- 4. Confirmed: 'Berlin area' or 'Berlin - Mitte' --}}
        <div class="flex items-center justify-between gap-3 p-3 bg-surface-container-low rounded-xl" data-area-state="confirmed">
            <div class="flex items-center gap-2 min-w-0">
                <span class="material-symbols-outlined text-lg text-primary shrink-0" style="font-variation-settings: 'FILL' 1" aria-hidden="true">check_circle</span>
                <span class="text-sm font-medium text-on-surface truncate">
                    {{ $area->districtName() !== null
                        ? __('location.content_area_neighborhood', ['city' => $area->cityName(), 'district' => $area->districtName()])
                        : __('location.content_area_hub', ['city' => $area->cityName()]) }}
                </span>
            </div>
            <div class="flex items-center gap-3 shrink-0">
                <button type="button" wire:click="change"
                        class="text-xs text-on-surface-variant hover:text-primary transition-colors">
                    {{ __('common.action_change') }}
                </button>
                @unless ($isOnboarding)
                    <button type="button" wire:click="remove"
                            class="text-xs text-error hover:brightness-110 transition-colors">
                        {{ __('common.action_remove') }}
                    </button>
                @endunless
            </div>
        </div>
    @else
        @if ($chosen !== null)
            {{-- 3. Refinement, above the list the member still picks from --}}
            <div class="p-4 mb-4 space-y-3 rounded-xl bg-surface-container-low border border-outline-variant/20" data-area-state="refinement">
                <div class="flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary" style="font-variation-settings: 'FILL' 1" aria-hidden="true">location_on</span>
                    <p class="text-sm font-medium text-on-surface">{{ $hubLabel($chosen) }}</p>
                </div>

                <p class="text-sm font-medium text-on-surface">
                    {{ __('location.heading_pin_your_neighborhood') }}
                    <span class="text-xs font-normal text-on-surface-variant">{{ __('common.content_optional') }}</span>
                </p>

                @if ($detectFailed)
                    <p class="text-sm text-error" role="alert">{{ __('location.error_could_not_detect_neighborhood') }}</p>
                @endif

                @if ($pendingCell !== null)
                    <p class="text-sm text-on-surface" role="status">
                        {{ __('location.content_device_neighborhood_found', ['city' => $chosen->displayName()]) }}
                        @if ($pendingDistrict !== null)
                            <span class="font-medium">{{ $pendingDistrict }}</span>
                        @endif
                    </p>
                @endif

                <button type="button" wire:click="useDeviceLocation" class="{{ $secondaryButton }} w-full">
                    <span class="material-symbols-outlined text-base align-middle me-1" aria-hidden="true">my_location</span>
                    {{ __('location.action_use_my_device_location') }}
                </button>

                {{-- On submit only — never per keystroke (D360) --}}
                <form wire:submit="searchDistrict" class="flex gap-2">
                    <label for="area-district-search" class="sr-only">{{ __('location.field_search_district') }}</label>
                    <input type="text" id="area-district-search" wire:model="district"
                           placeholder="{{ __('location.placeholder_search_district') }}"
                           autocomplete="off" class="{{ $input }}" />
                    <button type="submit" class="{{ $secondaryButton }} shrink-0">{{ __('location.action_search') }}</button>
                </form>
                @error('district') <p class="text-sm text-error" role="alert">{{ $message }}</p> @enderror

                @if ($districtResults !== [])
                    <ul role="listbox" aria-label="{{ __('location.aria_area_district_results') }}" class="space-y-1">
                        @foreach ($districtResults as $index => $place)
                            <li>
                                <button type="button" role="option" aria-selected="false" id="area-district-option-{{ $index }}"
                                        wire:click="chooseDistrict({{ $index }})" class="{{ $option }}">
                                    <span class="block font-medium text-on-surface">{{ $place['name'] }}</span>
                                    <span class="block text-xs text-on-surface-variant">{{ $place['display_name'] }}</span>
                                </button>
                            </li>
                        @endforeach
                    </ul>
                @endif

                <button type="button" wire:click="confirm" class="{{ $primaryButton }} w-full">
                    {{ __('location.action_yes_area', ['area' => $pendingCell !== null && $pendingDistrict !== null
                        ? __('location.content_area_neighborhood', ['city' => $chosen->displayName(), 'district' => $pendingDistrict])
                        : $hubLabel($chosen)]) }}
                </button>
            </div>
        @elseif ($suggested !== null && ! $listOpen)
            {{-- 1. Suggestion: one tap --}}
            <div class="space-y-4" data-area-state="suggestion">
                <div class="flex items-center gap-3 p-4 rounded-xl bg-primary-container/20 border border-primary/20">
                    <span class="material-symbols-outlined text-primary" style="font-variation-settings: 'FILL' 1" aria-hidden="true">location_on</span>
                    <p class="text-sm font-medium text-on-surface">
                        {{ __('location.content_we_think_you_re_in_city_area', ['city' => $suggested->displayName()]) }}
                    </p>
                </div>

                <div class="flex flex-wrap gap-3">
                    <button type="button" wire:click="confirm" class="{{ $primaryButton }} flex-1">
                        {{ __('location.action_yes_area', ['area' => $hubLabel($suggested)]) }}
                    </button>
                    <button type="button" wire:click="chooseDifferentArea" class="{{ $secondaryButton }}">
                        {{ __('location.action_choose_a_different_area') }}
                    </button>
                </div>

                {{-- The refinement of the suggested hub, named as one. The one tap above stays at hub precision (D353); this is the way to a neighborhood that used to hide behind "Choose a different area". --}}
                <button type="button" wire:click="refineSuggestion"
                        class="block text-sm text-on-surface-variant hover:text-primary transition-colors">
                    {{ __('location.heading_pin_your_neighborhood') }}
                </button>
            </div>
        @endif

        @if ($showList)
            {{-- 2. Hub list, registry search (combobox over our own index), elsewhere search --}}
            <div class="space-y-3" data-area-state="list">
                @if ($hubs->isNotEmpty())
                    <ul class="grid grid-cols-1 sm:grid-cols-2 gap-2" aria-label="{{ __('location.aria_area_popular_hubs') }}">
                        @foreach ($hubs as $hub)
                            <li>
                                <button type="button" wire:click="chooseHub('{{ $hub->id }}')"
                                        aria-pressed="{{ $chosen?->is($hub) ? 'true' : 'false' }}"
                                        class="w-full text-left px-3 py-2 rounded-lg border transition-colors {{
                                            $chosen?->is($hub)
                                                ? 'border-primary/40 bg-primary-container/20'
                                                : 'border-outline-variant/30 hover:bg-surface-container-low'
                                        }}">
                                    <span class="block text-sm font-medium text-on-surface">{{ $hub->displayName() }}</span>
                                    @if ($countryLabel($hub->country) !== null)
                                        <span class="block text-xs text-on-surface-variant">{{ $countryLabel($hub->country) }}</span>
                                    @endif
                                </button>
                            </li>
                        @endforeach
                    </ul>
                @endif

                <div x-data>
                    <label for="area-search" class="block text-sm font-medium text-on-surface mb-1">
                        {{ __('location.field_search_your_area') }}
                    </label>

                    <input type="text" id="area-search" role="combobox" aria-autocomplete="list"
                           aria-haspopup="listbox" aria-expanded="{{ $registryOpen ? 'true' : 'false' }}"
                           aria-controls="area-registry-listbox" autocomplete="off"
                           wire:model="search" wire:input.debounce.300ms="searchRegistry" wire:keydown.escape="closeRegistry"
                           placeholder="{{ __('location.placeholder_search_your_area') }}"
                           class="{{ $input }}"
                           @keydown.arrow-down.prevent="$root.querySelector('#area-registry-listbox [role=option]')?.focus()" />

                    {{-- Present before it changes, so a screen reader announces the count --}}
                    <p role="status" aria-live="polite" class="mt-1 text-xs text-on-surface-variant">
                        @if ($registryOpen)
                            {{ trans_choice('location.content_registry_result_count', $registryResults->count()) }}
                        @endif
                    </p>
                    @error('search') <p class="mt-1 text-sm text-error" role="alert">{{ $message }}</p> @enderror

                    @if ($registryOpen)
                        <div id="area-registry-listbox" role="listbox" aria-label="{{ __('location.aria_area_registry_listbox') }}"
                             class="mt-1 rounded-lg border border-outline-variant/20 bg-surface-container-low shadow-sm">
                            @forelse ($registryResults as $index => $match)
                                <button type="button" role="option" aria-selected="false" id="area-registry-option-{{ $index }}"
                                        wire:click="chooseHub('{{ $match->id }}')" class="{{ $option }}"
                                        @keydown.arrow-down.prevent="$el.nextElementSibling?.focus()"
                                        @keydown.arrow-up.prevent="$el.previousElementSibling ? $el.previousElementSibling.focus() : $root.querySelector('#area-search').focus()">
                                    <span class="font-medium text-on-surface">{{ $match->displayName() }}</span>
                                    @if ($countryLabel($match->country) !== null)
                                        <span class="text-xs text-on-surface-variant"> · {{ $countryLabel($match->country) }}</span>
                                    @endif
                                </button>
                            @empty
                                <p class="px-3 py-2 text-sm text-on-surface-variant">{{ __('location.content_no_area_matches') }}</p>
                            @endforelse
                        </div>
                    @endif
                </div>

                <button type="button" wire:click="searchElsewhere"
                        class="text-sm text-primary hover:underline">
                    {{ __('location.action_not_listed_search_elsewhere') }}
                </button>

                @if ($candidates !== [])
                    <div>
                        <p class="text-sm font-medium text-on-surface mb-1">{{ __('location.content_elsewhere_results') }}</p>
                        <ul aria-label="{{ __('location.aria_area_candidates') }}" class="space-y-1">
                            @foreach ($candidates as $index => $candidate)
                                <li>
                                    <button type="button" wire:click="chooseCandidate({{ $index }})" class="{{ $option }}">
                                        <span class="font-medium text-on-surface">{{ $candidate['name'] }}</span>
                                        @if ($countryLabel($candidate['country_code'] ?? null) !== null)
                                            <span class="text-xs text-on-surface-variant"> · {{ $countryLabel($candidate['country_code']) }}</span>
                                        @endif
                                    </button>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @elseif ($elsewhereSearched)
                    <p class="text-sm text-on-surface-variant">{{ __('location.content_no_elsewhere_results') }}</p>
                @endif
            </div>
        @endif
    @endif

    @if ($isOnboarding)
        {{-- 5. Skip is always visible while onboarding --}}
        <button type="button" wire:click="skip"
                class="mt-4 text-sm text-on-surface-variant hover:text-primary transition-colors">
            {{ __('location.action_skip_for_now') }}
        </button>
    @endif
</div>
