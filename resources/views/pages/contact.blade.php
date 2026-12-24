<x-public-layout>

    @if ($turnstileSiteKey !== null)
        @push('head-links')
            <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
        @endpush
    @endif

    <x-hero :title="__('pages.content_contact_us')" :subtitle="__('common.content_have_a_question_suggestion_or')" />

    <section class="py-16 sm:py-20 bg-surface">
        <div class="max-w-6xl mx-auto px-4 sm:px-6">
            <div class="grid grid-cols-1 lg:grid-cols-2 gap-12">
                {{-- Contact Form --}}
                <div>
                    <h2 class="text-2xl font-heading font-bold tracking-tight text-on-surface mb-6">{{ __('pages.field_send_us_a_message') }}</h2>

                    @if(session('success'))
                        <div class="mb-6 p-4 bg-secondary-container border border-secondary/20 rounded-lg" role="status" aria-live="polite">
                            <div class="flex items-center gap-2">
                                <span class="material-symbols-outlined text-secondary text-lg shrink-0" aria-hidden="true">check_circle</span>
                                <p class="text-sm text-on-secondary-container">{{ session('success') }}</p>
                            </div>
                        </div>
                    @endif

                    @error('form')
                        <div class="mb-6 p-4 bg-error-container border border-error/20 rounded-lg" role="alert">
                            <p class="text-sm text-on-error-container">{{ $message }}</p>
                        </div>
                    @enderror

                    <form method="POST" action="{{ route('contact.submit') }}" class="space-y-5">
                        @csrf

                        {{-- Time trap: the server drops a submission posted sooner
                             than ContactFormGate::MIN_FORM_AGE_SECONDS after this
                             page was rendered. --}}
                        <input type="hidden" name="form_loaded_at" value="{{ now()->getTimestamp() }}" />

                        {{-- Honeypot: hidden and out of the tab order, so a person
                             never fills it; a script that completes every field
                             does, and the server drops the submission. --}}
                        <div class="hidden" aria-hidden="true">
                            <input type="text" name="website" tabindex="-1" autocomplete="off" />
                        </div>

                        {{-- Category --}}
                        <div>
                            <label for="category" class="block text-sm font-medium text-on-surface-variant mb-1">{{ __('support.field_category') }}</label>
                            <select name="category" id="category"
                                aria-invalid="@error('category') true @else false @enderror"
                                aria-describedby="category-error"
                                class="w-full bg-surface-container-high border border-transparent rounded-md text-on-surface focus:border-secondary/20 focus:ring-2 focus:ring-secondary/20 shadow-xs">
                                <option value="general" @selected(old('category', 'general') === 'general')>{{ __('support.category_general') }}</option>
                                <option value="account_recovery" @selected(old('category') === 'account_recovery')>{{ __('support.category_account_recovery') }}</option>
                            </select>
                            @error('category')
                                <p id="category-error" class="mt-1 text-sm text-error">{{ $message }}</p>
                            @enderror
                        </div>

                        {{-- Name --}}
                        <div>
                            <label for="name" class="block text-sm font-medium text-on-surface-variant mb-1">{{ __('common.field_name') }} <span class="text-error">*</span></label>
                            <input type="text" name="name" id="name" value="{{ old('name') }}"
                                aria-invalid="@error('name') true @else false @enderror"
                                aria-describedby="name-error"
                                class="w-full bg-surface-container-high border border-transparent rounded-md text-on-surface placeholder:text-outline focus:border-secondary/20 focus:ring-2 focus:ring-secondary/20 shadow-xs"
                                required />
                            @error('name')
                                <p id="name-error" class="mt-1 text-sm text-error">{{ $message }}</p>
                            @enderror
                        </div>

                        {{-- Email --}}
                        <div>
                            <label for="email" class="block text-sm font-medium text-on-surface-variant mb-1">{{ __('emails.field_email') }} <span class="text-error">*</span></label>
                            <input type="email" name="email" id="email" value="{{ old('email') }}"
                                aria-invalid="@error('email') true @else false @enderror"
                                aria-describedby="email-error"
                                class="w-full bg-surface-container-high border border-transparent rounded-md text-on-surface placeholder:text-outline focus:border-secondary/20 focus:ring-2 focus:ring-secondary/20 shadow-xs"
                                required />
                            @error('email')
                                <p id="email-error" class="mt-1 text-sm text-error">{{ $message }}</p>
                            @enderror
                        </div>

                        {{-- Subject --}}
                        <div>
                            <label for="subject" class="block text-sm font-medium text-on-surface-variant mb-1">{{ __('common.content_subject') }}</label>
                            <input type="text" name="subject" id="subject" value="{{ old('subject') }}"
                                aria-invalid="@error('subject') true @else false @enderror"
                                aria-describedby="subject-error"
                                class="w-full bg-surface-container-high border border-transparent rounded-md text-on-surface placeholder:text-outline focus:border-secondary/20 focus:ring-2 focus:ring-secondary/20 shadow-xs" />
                            @error('subject')
                                <p id="subject-error" class="mt-1 text-sm text-error">{{ $message }}</p>
                            @enderror
                        </div>

                        {{-- Message --}}
                        <div>
                            <label for="message" class="block text-sm font-medium text-on-surface-variant mb-1">{{ __('common.content_message') }} <span class="text-error">*</span></label>
                            <textarea name="message" id="message" rows="6"
                                aria-invalid="@error('message') true @else false @enderror"
                                aria-describedby="message-error"
                                class="w-full bg-surface-container-high border border-transparent rounded-md text-on-surface placeholder:text-outline focus:border-secondary/20 focus:ring-2 focus:ring-secondary/20 shadow-xs"
                                required>{{ old('message') }}</textarea>
                            @error('message')
                                <p id="message-error" class="mt-1 text-sm text-error">{{ $message }}</p>
                            @enderror
                        </div>

                        @if ($turnstileSiteKey !== null)
                            <div
                                class="cf-turnstile"
                                data-sitekey="{{ $turnstileSiteKey }}"
                                data-theme="auto"
                            ></div>
                        @endif

                        <button type="submit"
                            class="inline-flex items-center px-6 py-3 bg-primary text-on-primary rounded-xl font-semibold hover:brightness-110 transition-all text-sm">
                            <span class="material-symbols-outlined mr-2 text-base" aria-hidden="true">mail</span>
                            {{ __('common.field_send_message') }}
                        </button>
                    </form>
                </div>

                {{-- Contact Info --}}
                <div>
                    <h2 class="text-2xl font-heading font-bold tracking-tight text-on-surface mb-6">{{ __('common.content_other_ways_to_reach_us') }}</h2>

                    <div class="space-y-6">
                        <div class="flex items-start gap-4">
                            <div class="w-10 h-10 bg-primary/10 rounded-lg flex items-center justify-center shrink-0">
                                <span class="material-symbols-outlined text-primary text-lg" aria-hidden="true">mail</span>
                            </div>
                            <div>
                                <h3 class="font-medium text-on-surface">{{ __('emails.field_email') }}</h3>
                                <p class="mt-1 text-sm text-on-surface-variant">{{ __('common.content_for_general_inquiries_and_support') }}</p>
                                {{-- Real addresses from config/company.php (M066/S08/T04) — config is
                                     the single source of truth for contact data, same as impressum
                                     and privacy. Labels stay in lang/, values come from config. --}}
                                <div class="mt-3 space-y-1.5 text-sm">
                                    <p>
                                        <span class="text-on-surface-variant">{{ __('pages.field_email_support') }}:</span>
                                        <a href="mailto:{{ config('company.contact.support') }}" class="font-medium text-primary hover:underline">{{ config('company.contact.support') }}</a>
                                    </p>
                                    <p>
                                        <span class="text-on-surface-variant">{{ __('pages.field_email_general') }}:</span>
                                        <a href="mailto:{{ config('company.contact.general') }}" class="font-medium text-primary hover:underline">{{ config('company.contact.general') }}</a>
                                    </p>
                                </div>
                            </div>
                        </div>

                        <div class="flex items-start gap-4">
                            <div class="w-10 h-10 bg-primary/10 rounded-lg flex items-center justify-center shrink-0">
                                <span class="material-symbols-outlined text-primary text-lg" aria-hidden="true">schedule</span>
                            </div>
                            <div>
                                <h3 class="font-medium text-on-surface">{{ __('common.field_response_time') }}</h3>
                                <p class="mt-1 text-sm text-on-surface-variant">{{ __('common.content_we_typically_respond_within_24') }}</p>
                            </div>
                        </div>

                        <div class="flex items-start gap-4">
                            <div class="w-10 h-10 bg-primary/10 rounded-lg flex items-center justify-center shrink-0">
                                <span class="material-symbols-outlined text-primary text-lg" aria-hidden="true">groups</span>
                            </div>
                            <div>
                                <h3 class="font-medium text-on-surface">{{ __('common.heading_community') }}</h3>
                                <p class="mt-1 text-sm text-on-surface-variant">{{ __('events.content_join_events_connect_with_other') }}</p>
                                <a href="{{ route('events.index') }}" wire:navigate class="mt-2 inline-flex items-center text-sm font-medium text-primary hover:underline">
                                    {{ __('events.action_browse_events') }}
                                </a>
                            </div>
                        </div>
                    </div>

                    {{-- FAQ pointer (M066/S08/T02): the two-question stub moved to
                         the real /faq page; this block is the remaining-questions
                         path back to the form above. --}}
                    <div class="mt-10 pt-10 border-t border-outline-variant">
                        <h3 class="font-heading font-semibold text-on-surface text-lg mb-2">{{ __('faq.heading_faq') }}</h3>
                        <p class="text-sm text-on-surface-variant">{{ __('pages.content_faq_pointer_body') }}</p>
                        <a href="{{ route('faq') }}" wire:navigate class="mt-4 inline-flex items-center text-sm font-medium text-primary hover:underline">
                            {{ __('pages.action_browse_the_faq') }} →
                        </a>
                        <p class="mt-6 text-sm text-on-surface-variant">{{ __('pages.content_faq_pointer_still_stuck') }}</p>
                    </div>
                </div>
            </div>
        </div>
    </section>
</x-public-layout>
