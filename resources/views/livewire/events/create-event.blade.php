@section('title', __('events.action_create_event'))

<div class="py-8 bg-surface">
    <div class="max-w-3xl mx-auto px-4 sm:px-6 space-y-6">
        {{-- Page Header --}}
        <div>
            <div class="flex items-center gap-3 mb-1">
                <a href="{{ route('events.index') }}" wire:navigate aria-label="{{ __('events.action_back_to_events') }}" class="text-on-surface-variant hover:text-on-surface transition-colors">
                    <span class="material-symbols-outlined text-xl" aria-hidden="true">arrow_back</span>
                </a>
                <h1 class="text-2xl font-heading font-bold tracking-tight text-on-surface">{{ __('events.action_create_event') }}</h1>
            </div>
            <p class="ml-8 text-sm text-on-surface-variant">{{ __('events.action_set_up_a_new_event_for_your_participants') }}</p>
        </div>

        {{-- Step Indicator --}}
        <div class="bg-surface-container-low rounded-xl shadow-ambient p-4">
            <div class="flex items-center justify-between">
                @php
                    $stepLabels = [1 => __('profile.content_basic_info'), 2 => __('common.content_venue'), 3 => __('billing.field_fees_registration'), 4 => __('profile.content_rules_settings')];
                @endphp
                @foreach($stepLabels as $num => $label)
                    <button wire:click="goToStep({{ $num }})" aria-label="{{ __('common.content_step_x_of_y', ['current' => $num, 'total' => count($stepLabels)]) }}: {{ $label }}"
                            class="flex items-center gap-2 text-sm {{ $step === $num ? 'text-primary font-semibold' : ($step > $num ? 'text-secondary' : 'text-on-surface-variant/50') }}">
                        <span class="w-7 h-7 rounded-full flex items-center justify-center text-xs font-bold border-2 {{ $step === $num ? 'border-primary bg-primary text-on-primary' : ($step > $num ? 'border-secondary bg-secondary text-on-secondary' : 'border-outline text-on-surface-variant/50') }}">
                            @if($step > $num)
                                ✓
                            @else
                                {{ $num }}
                            @endif
                        </span>
                        <span class="hidden sm:inline">{{ $label }}</span>
                    </button>
                    @if(!$loop->last)
                        <div class="flex-1 h-0.5 mx-1 {{ $step > $num ? 'bg-secondary' : 'bg-outline-variant/30' }}"></div>
                    @endif
                @endforeach
            </div>
            {{-- Current-step name: labels hide below sm, leaving four bare
                 circles on phones — surface the active step explicitly. --}}
            <p class="mt-2 text-xs text-on-surface-variant sm:hidden" aria-live="polite">
                {{ __('common.content_step_x_of_y', ['current' => $step, 'total' => count($stepLabels)]) }} · {{ $stepLabels[$step] }}
            </p>
        </div>

        {{-- Flash --}}
        @if(session()->has('error'))
            <div class="bg-error-container border border-error/20 rounded-lg p-3 text-sm text-on-error-container" role="alert" aria-live="polite">
                {{ session('error') }}
            </div>
        @endif

        {{-- Step 1: Basic Info --}}
        @if($step === 1)
        <section class="bg-surface-container-low rounded-xl shadow-ambient p-6 space-y-4">
            <h2 class="text-lg font-medium text-on-surface font-heading">{{ __('profile.content_basic_information') }}</h2>

            <div>
                <label for="content-language" class="block text-sm font-medium text-on-surface-variant mb-1">{{ __('events.field_content_language') }} <span class="text-error" title="{{ __('common.content_required') }}">*</span></label>
                <select id="content-language" wire:model="language" class="w-full bg-surface-container-high border border-transparent rounded-md text-on-surface focus:border-secondary/20 focus:ring-2 focus:ring-secondary/20 shadow-xs">
                    @foreach(\App\Enums\ContentLanguage::cases() as $lang)
                        <option value="{{ $lang->value }}">{{ $lang->label() }}</option>
                    @endforeach
                </select>
                @error('language') <p class="mt-1 text-sm text-error">{{ $message }}</p> @enderror
            </div>

            {{-- Translatable fields (name + short_description + description) rendered via locale-aware section --}}
            @php
                $allLocales = $this->getAllLocales();
                $baselineLocale = $this->getBaselineLocale();
            @endphp
            <x-forms.translatable-section
                :fields="[
                    ['name' => 'name', 'label' => __('events.field_event_name'), 'placeholder' => __('events.placeholder_event_name')],
                    ['name' => 'short_description', 'label' => __('common.field_short_description'), 'maxlength' => 500, 'placeholder' => __('events.placeholder_one_liner_for_listings')],
                    ['name' => 'description', 'label' => __('common.field_full_description'), 'type' => 'textarea', 'rows' => 5, 'placeholder' => __('events.placeholder_detailed_event_description')],
                ]"
                :active-locale="$activeLocale"
                :baseline-locale="$baselineLocale"
                :all-locales="$allLocales"
                :required="['name']"
                inputClass="w-full bg-surface-container-high border border-transparent rounded-md text-on-surface placeholder:text-outline focus:border-secondary/20 focus:ring-2 focus:ring-secondary/20 shadow-xs"
            />

            <div>
                <label for="event-type" class="block text-sm font-medium text-on-surface-variant mb-1">{{ __('events.content_event_type') }} <span class="text-error" title="{{ __('common.content_required') }}">*</span></label>
                <select id="event-type" wire:model="type" class="w-full bg-surface-container-high border border-transparent rounded-md text-on-surface focus:border-secondary/20 focus:ring-2 focus:ring-secondary/20 shadow-xs">
                    @foreach(\App\Enums\EventType::cases() as $typeCase)
                        <option value="{{ $typeCase->value }}">{{ $typeCase->label() }}</option>
                    @endforeach
                </select>
                @error('type') <p class="mt-1 text-sm text-error">{{ $message }}</p> @enderror
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label for="event-start-date" class="block text-sm font-medium text-on-surface-variant mb-1">{{ __('common.field_start_date') }} <span class="text-error" title="{{ __('common.content_required') }}">*</span></label>
                    <input type="date" id="event-start-date" wire:model="start_date"
                           class="w-full bg-surface-container-high border border-transparent rounded-md text-on-surface focus:border-secondary/20 focus:ring-2 focus:ring-secondary/20 shadow-xs" />
                    @error('start_date') <p class="mt-1 text-sm text-error">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="event-end-date" class="block text-sm font-medium text-on-surface-variant mb-1">{{ __('common.field_end_date') }} <span class="text-error" title="{{ __('common.content_required') }}">*</span></label>
                    <input type="date" id="event-end-date" wire:model="end_date"
                           class="w-full bg-surface-container-high border border-transparent rounded-md text-on-surface focus:border-secondary/20 focus:ring-2 focus:ring-secondary/20 shadow-xs" />
                    @error('end_date') <p class="mt-1 text-sm text-error">{{ $message }}</p> @enderror
                </div>
            </div>
        </section>
        @endif

        {{-- Step 2: Venue --}}
        @if($step === 2)
        <section class="bg-surface-container-low rounded-xl shadow-ambient p-6 space-y-4">
            <h2 class="text-lg font-medium text-on-surface font-heading">{{ __('location.content_venue_details') }}</h2>
            <p class="text-sm text-on-surface-variant">{{ __('location.content_all_venue_fields_are_optional') }}</p>

            {{-- Place picker (M086/S06-T03): a stored venue, or a place that is created when the
                 event saves. Its choice arrives as the place-selected / location-removed events
                 the component listens to; nothing in `locations` exists before the save. --}}
            <livewire:components.venue-picker :location-id="$location_id" :show-instructions="false" />

            {{-- A place the organizer chose that can no longer be resolved when the event saves:
                 the picker has been reset, the organizer chooses again here. --}}
            @error('location_id')
                <p class="mt-2 text-sm text-error" role="alert">{{ $message }}</p>
            @enderror

            @php $placeChosen = $this->placeChosen(); @endphp

            @if($placeChosen)
                <p class="text-sm text-on-surface-variant" role="status">{{ __('events.content_venue_follows_place') }}</p>
            @endif

            {{-- Free text, the display fallback when no place is chosen. With a place chosen the
                 inputs show what the save writes and are read-only. --}}
            <details{{ $placeChosen ? '' : ' open' }} class="group">
                <summary class="cursor-pointer text-sm font-medium text-on-surface select-none">{{ __('events.action_enter_details_manually') }}</summary>

                <div class="mt-4 space-y-4">
                    <div>
                        <label for="event-venue-name" class="block text-sm font-medium text-on-surface-variant mb-1">{{ __('location.field_venue_name') }}</label>
                        <input type="text" id="event-venue-name" wire:model="venue_name" placeholder="{{ __('events.placeholder_venue_name') }}" {{ $placeChosen ? 'readonly' : '' }}
                               class="w-full bg-surface-container-high border border-transparent rounded-md text-on-surface read-only:text-on-surface-variant read-only:cursor-default placeholder:text-outline focus:border-secondary/20 focus:ring-2 focus:ring-secondary/20 shadow-xs" />
                        @error('venue_name') <p class="mt-1 text-sm text-error">{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <label for="event-address" class="block text-sm font-medium text-on-surface-variant mb-1">{{ __('location.field_address') }}</label>
                        <textarea id="event-address" wire:model="venue_address" rows="2" placeholder="{{ __('events.placeholder_street_address') }}" {{ $placeChosen ? 'readonly' : '' }}
                                  class="w-full bg-surface-container-high border border-transparent rounded-md text-on-surface read-only:text-on-surface-variant read-only:cursor-default placeholder:text-outline focus:border-secondary/20 focus:ring-2 focus:ring-secondary/20 shadow-xs"></textarea>
                        @error('venue_address') <p class="mt-1 text-sm text-error">{{ $message }}</p> @enderror
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <div>
                            <label for="event-city" class="block text-sm font-medium text-on-surface-variant mb-1">{{ __('location.field_city') }}</label>
                            <input type="text" id="event-city" wire:model="city" placeholder="{{ __('common.placeholder_city') }}" {{ $placeChosen ? 'readonly' : '' }}
                                   class="w-full bg-surface-container-high border border-transparent rounded-md text-on-surface read-only:text-on-surface-variant read-only:cursor-default placeholder:text-outline focus:border-secondary/20 focus:ring-2 focus:ring-secondary/20 shadow-xs" />
                            @error('city') <p class="mt-1 text-sm text-error">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="event-country" class="block text-sm font-medium text-on-surface-variant mb-1">{{ __('location.field_country') }}</label>
                            <input type="text" id="event-country" wire:model="country" maxlength="3" placeholder="{{ __('common.placeholder_country') }}" {{ $placeChosen ? 'readonly' : '' }}
                                   class="w-full bg-surface-container-high border border-transparent rounded-md text-on-surface read-only:text-on-surface-variant read-only:cursor-default placeholder:text-outline focus:border-secondary/20 focus:ring-2 focus:ring-secondary/20 shadow-xs" />
                            @error('country') <p class="mt-1 text-sm text-error">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="event-postal-code" class="block text-sm font-medium text-on-surface-variant mb-1">{{ __('location.field_postal_code') }}</label>
                            <input type="text" id="event-postal-code" wire:model="postal_code" placeholder="{{ __('events.placeholder_postal_code') }}" {{ $placeChosen ? 'readonly' : '' }}
                                   class="w-full bg-surface-container-high border border-transparent rounded-md text-on-surface read-only:text-on-surface-variant read-only:cursor-default placeholder:text-outline focus:border-secondary/20 focus:ring-2 focus:ring-secondary/20 shadow-xs" />
                            @error('postal_code') <p class="mt-1 text-sm text-error">{{ $message }}</p> @enderror
                        </div>
                    </div>
                </div>
            </details>
        </section>
        @endif

        {{-- Step 3: Fees & Registration --}}
        @if($step === 3)
        <section class="bg-surface-container-low rounded-xl shadow-ambient p-6 space-y-4">
            <h2 class="text-lg font-medium text-on-surface font-heading">{{ __('billing.field_registration_fees') }}</h2>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label for="event-max-participants" class="block text-sm font-medium text-on-surface-variant mb-1">{{ __('events.field_max_participants') }}</label>
                    <input type="number" id="event-max-participants" wire:model="max_participants" min="1" placeholder="{{ __('common.content_unlimited') }}"
                           class="w-full bg-surface-container-high border border-transparent rounded-md text-on-surface placeholder:text-outline focus:border-secondary/20 focus:ring-2 focus:ring-secondary/20 shadow-xs" />
                    @error('max_participants') <p class="mt-1 text-sm text-error">{{ $message }}</p> @enderror
                </div>
            </div>

            <h3 class="text-md font-medium text-on-surface pt-2">{{ __('billing.field_fees') }} <span class="text-xs text-on-surface-variant">({{ __('events.hint_amounts_in_eur') }})</span></h3>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label for="event-individual-fee" class="block text-sm font-medium text-on-surface-variant mb-1">{{ __('billing.field_individual_registration_fee') }}</label>
                    <input type="number" id="event-individual-fee" wire:model="individual_registration_fee" min="0" step="0.01" placeholder="{{ __('events.placeholder_0_free') }}"
                           class="w-full bg-surface-container-high border border-transparent rounded-md text-on-surface placeholder:text-outline focus:border-secondary/20 focus:ring-2 focus:ring-secondary/20 shadow-xs" />
                    @error('individual_registration_fee') <p class="mt-1 text-sm text-error">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="event-early-bird-discount" class="block text-sm font-medium text-on-surface-variant mb-1">{{ __('billing.content_early_bird_discount') }}</label>
                    <input type="number" id="event-early-bird-discount" wire:model="early_bird_discount" min="0" step="0.01" placeholder="{{ __('common.content_no_discount') }}"
                           class="w-full bg-surface-container-high border border-transparent rounded-md text-on-surface placeholder:text-outline focus:border-secondary/20 focus:ring-2 focus:ring-secondary/20 shadow-xs" />
                    @error('early_bird_discount') <p class="mt-1 text-sm text-error">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="event-early-bird-deadline" class="block text-sm font-medium text-on-surface-variant mb-1">{{ __('billing.content_early_bird_deadline') }}</label>
                    <input type="datetime-local" id="event-early-bird-deadline" wire:model="early_bird_deadline"
                           class="w-full bg-surface-container-high border border-transparent rounded-md text-on-surface focus:border-secondary/20 focus:ring-2 focus:ring-secondary/20 shadow-xs" />
                    @error('early_bird_deadline') <p class="mt-1 text-sm text-error">{{ $message }}</p> @enderror
                </div>
            </div>

            <h3 class="text-md font-medium text-on-surface pt-2">{{ __('events.content_registration_window') }}</h3>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label for="event-reg-opens" class="block text-sm font-medium text-on-surface-variant mb-1">{{ __('common.content_opens_at') }}</label>
                    <input type="datetime-local" id="event-reg-opens" wire:model="registration_opens_at"
                           class="w-full bg-surface-container-high border border-transparent rounded-md text-on-surface focus:border-secondary/20 focus:ring-2 focus:ring-secondary/20 shadow-xs" />
                    @error('registration_opens_at') <p class="mt-1 text-sm text-error">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="event-reg-closes" class="block text-sm font-medium text-on-surface-variant mb-1">{{ __('common.content_closes_at') }}</label>
                    <input type="datetime-local" id="event-reg-closes" wire:model="registration_closes_at"
                           class="w-full bg-surface-container-high border border-transparent rounded-md text-on-surface focus:border-secondary/20 focus:ring-2 focus:ring-secondary/20 shadow-xs" />
                    @error('registration_closes_at') <p class="mt-1 text-sm text-error">{{ $message }}</p> @enderror
                </div>
            </div>
        </section>
        @endif

        {{-- Step 4: Rules & Settings --}}
        @if($step === 4)
        <section class="bg-surface-container-low rounded-xl shadow-ambient p-6 space-y-4">
            <h2 class="text-lg font-medium text-on-surface font-heading">{{ __('profile.content_rules_settings') }}</h2>

            <div>
                <label for="event-rules" class="block text-sm font-medium text-on-surface-variant mb-1">{{ __('common.content_rules') }} <span class="text-xs text-on-surface-variant">({{ __('common.content_one_per_line') }})</span></label>
                <textarea id="event-rules" wire:model="rules" rows="5" placeholder="{{ __('events.placeholder_enter_each_rule') }}"
                          class="w-full bg-surface-container-high border border-transparent rounded-md text-on-surface placeholder:text-outline focus:border-secondary/20 focus:ring-2 focus:ring-secondary/20 shadow-xs"></textarea>
                @error('rules') <p class="mt-1 text-sm text-error">{{ $message }}</p> @enderror
            </div>

            <div>
                <label for="event-schedule" class="block text-sm font-medium text-on-surface-variant mb-1">{{ __('campaigns.content_schedule') }} <span class="text-xs text-on-surface-variant">({{ __('common.content_one_item_per_line') }})</span></label>
                <textarea id="event-schedule" wire:model="schedule" rows="4" placeholder="{{ __('events.placeholder_enter_schedule_items') }}"
                          class="w-full bg-surface-container-high border border-transparent rounded-md text-on-surface placeholder:text-outline focus:border-secondary/20 focus:ring-2 focus:ring-secondary/20 shadow-xs"></textarea>
                @error('schedule') <p class="mt-1 text-sm text-error">{{ $message }}</p> @enderror
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label for="event-contact-email" class="block text-sm font-medium text-on-surface-variant mb-1">{{ __('emails.field_contact_email') }}</label>
                    <input type="email" id="event-contact-email" wire:model="contact_email" placeholder="{{ __('events.placeholder_organizer_email') }}"
                           class="w-full bg-surface-container-high border border-transparent rounded-md text-on-surface placeholder:text-outline focus:border-secondary/20 focus:ring-2 focus:ring-secondary/20 shadow-xs" />
                    @error('contact_email') <p class="mt-1 text-sm text-error">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="event-contact-phone" class="block text-sm font-medium text-on-surface-variant mb-1">{{ __('common.field_contact_phone') }}</label>
                    <input type="tel" id="event-contact-phone" wire:model="contact_phone" autocomplete="tel" placeholder="{{ \App\Support\PhoneNumber::example('DE') }}"
                           class="w-full bg-surface-container-high border border-transparent rounded-md text-on-surface placeholder:text-outline focus:border-secondary/20 focus:ring-2 focus:ring-secondary/20 shadow-xs" />
                    @error('contact_phone') <p class="mt-1 text-sm text-error">{{ $message }}</p> @enderror
                </div>
            </div>

            <div class="flex items-center gap-6 pt-2">
                <label class="flex items-center gap-2 cursor-pointer">
                    <input type="checkbox" id="event-is-public" wire:model="is_public" class="rounded-sm border-outline text-primary focus:ring-primary/20" />
                    <span class="text-sm text-on-surface-variant">{{ __('events.content_public_event') }}</span>
                </label>
            </div>
        </section>
        @endif

        {{-- Navigation Buttons --}}
        <div class="flex items-center justify-between">
            <div>
                @if($step > 1)
                    <button wire:click="previousStep"
                            class="inline-flex items-center min-h-11 px-4 py-2.5 text-on-surface-variant hover:text-on-surface text-sm transition-colors">
                        {{ __('common.content_back') }}
                    </button>
                @else
                    <a href="{{ route('events.index') }}" wire:navigate
                       class="inline-flex items-center min-h-11 px-4 py-2.5 text-on-surface-variant hover:text-on-surface text-sm transition-colors">
                        {{ __('common.action_cancel') }}
                    </a>
                @endif
            </div>
            <div>
                @if($step < self::MAX_STEPS)
                    <button wire:click="nextStep"
                            class="inline-flex items-center min-h-11 px-6 py-2.5 bg-primary text-on-primary rounded-lg hover:opacity-90 transition-opacity text-sm font-medium">
                        {{ __('common.action_next') }}
                    </button>
                @else
                    <button wire:click="create" wire:loading.attr="disabled"
                            class="inline-flex items-center min-h-11 px-6 py-2.5 bg-primary text-on-primary rounded-lg hover:opacity-90 transition-opacity text-sm font-medium">
                        <span wire:loading.remove>{{ __('events.action_create_event') }}</span>
                        <span wire:loading>{{ __('common.content_creating') }}</span>
                    </button>
                @endif
            </div>
        </div>
    </div>
</div>
