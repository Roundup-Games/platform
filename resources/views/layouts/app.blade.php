<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        {{-- CSRF Token --}}
        <meta name="csrf-token" content="{{ csrf_token() }}">

        {{-- PostHog Analytics meta tags (shared partial for consistent config/exclusion logic) --}}
        @include('partials.posthog-meta')
        @if($posthogEnabled ?? false)
            @isset($posthogIdentifyData)
            <script>window.__posthogUser={{ Illuminate\Support\Js::from($posthogIdentifyData) }}</script>
            @endisset
        @endif

        <title>@yield('title', __('profile.content_dashboard')) — {{ config('app.name', config('company.display_name')) }}</title>

        {{-- Favicons --}}
        <link rel="icon" type="image/png" sizes="32x32" href="/icons/favicon-32x32.png">
        <link rel="icon" type="image/png" sizes="16x16" href="/icons/favicon-16x16.png">
        <link rel="icon" href="/favicon.ico" sizes="any">

        {{-- Dark mode: apply class + critical background before paint to prevent flash --}}
        <script>
            (function() {
                var t = localStorage.getItem('theme');
                var dark = t === 'dark' || ((t === 'system' || t === null) && window.matchMedia('(prefers-color-scheme: dark)').matches);
                if (dark) document.documentElement.classList.add('dark');
            })();
        </script>
        <meta name="color-scheme" content="dark light">
        <style>
            body { background-color: #fbf9f1; }
            .dark body { background-color: #1b1c17; }
        </style>

        {{-- Fonts: self-hosted Inter (body) + Noto Serif (headings) + Material Symbols (icons) via @font-face in app.css --}}
        {{-- Material Symbols is subset to project icons — rebuild with build-tools/subset-icons.sh --}}
        {{-- Preload critical fonts (same as public-layout): without these the
             fonts are only discovered after app.css downloads + CSSOM builds,
             extending the font-display swap flash on first visit. --}}
        <link rel="preload" href="/fonts/inter-latin-var.woff2" as="font" type="font/woff2" crossorigin>
        <link rel="preload" href="/fonts/noto-serif-latin-var.woff2" as="font" type="font/woff2" crossorigin>

        {{-- DNS prefetch for external image CDN --}}
        <link rel="dns-prefetch" href="https://spg-images.s3.us-west-1.amazonaws.com">

        {{-- PWA --}}
        <link rel="manifest" href="/manifest.json">
        <meta name="theme-color" content="#835500">
        <meta name="apple-mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-status-bar-style" content="default">
        <link rel="apple-touch-icon" href="/icons/apple-touch-icon.png">

        {{-- PWA update toast translations (read by app.js). @js() produces safely-escaped JSON — addslashes() does not escape </script> or U+2028/29. --}}
        <script>window.__pwaUpdateToast=@js(['message' => __('common.content_update_available'), 'action' => __('common.field_update')]);window.__pwaOfflineToast=@js(['queued' => __('common.offline_action_queued'), 'offline' => __('common.offline_action_offline')]);</script>

        {{-- Timezone beacon config (R089): the beacon only arms for
             authenticated sessions; guests never fire the endpoint. --}}
        @if (auth()->check())
            <script>window.__timezoneBeacon=@js(['enabled' => true, 'url' => route('timezone.beacon')]);</script>
        @endif

        {{-- Remembered-account stamp (combined sign-in page): the method
             comes from the last_login_method session flag (set by the
             password login controller and every OAuth login path), so the
             chooser reflects how this browser actually signed in — more
             accurate than a click-time guess. site-header.js persists it
             to localStorage (device-side only, no credentials). --}}
        @if (auth()->check() && session('last_login_method') !== null)
            <script>window.__roundupAuthStamp=@js([
                'name' => auth()->user()->name,
                'email' => auth()->user()->email,
                'method' => session('last_login_method'),
            ]);</script>
        @endif

        {{-- Livewire config only — the actual Livewire+Alpine runtime is bundled
             through Vite (resources/js/app.js imports the vendor ESM build), so it
             loads as a spec-deferred module instead of a synchronous script tag
             that blocked parsing (CWV 2026-11, commit 30dc5171). This layout
             originally shipped WITHOUT the config — authenticated pages then
             kept Livewire's auto-injected livewire.min.js (inject_assets
             defaults true; config/livewire.php now disables it) alongside the
             bundled runtime, double-booting Alpine on every authed page: the
             second registration dies with "can't redefine non-configurable
             property '$persist'" and every Alpine/Livewire surface
             (settingsTabs, copyButton…) stays blank (live 2026-11-20). The
             config must execute before app.js runs; inline here in <head> that
             is guaranteed, since module scripts defer until after parse — the
             same guarantee public-layout.blade.php relies on. --}}
        @livewireScriptConfig

        {{-- Scripts --}}
        @vite(['resources/css/app.css', 'resources/js/app.js'])
        @include('partials.posthog-script')
    </head>
    <body class="font-sans text-on-surface antialiased bg-surface">
        {{-- Skip to content link --}}
        <a href="#main-content" class="sr-only focus:not-sr-only focus:absolute focus:top-2 focus:left-2 focus:z-100 focus:px-4 focus:py-2 focus:bg-primary focus:text-on-primary focus:rounded-lg focus:text-sm focus:font-semibold">{{ __('common.content_skip_to_content') }}</a>

        <div class="min-h-screen flex flex-col bg-surface">

            {{-- ============================================================ --}}
            {{-- Mobile Header — cream/amber with Material Symbols icons    --}}
            {{-- ============================================================ --}}
            <div class="lg:hidden bg-surface border-b border-outline-variant/15" x-data="{ open: false }">
                <div class="flex items-center justify-between px-4 py-3">
                    <a href="{{ route('home') }}" wire:navigate class="flex items-center gap-2">
                        @include('partials.logo', ['class' => 'h-10 w-auto'])
                    </a>
                    <button @click="open = !open" class="p-2 text-on-surface-variant hover:text-primary transition-colors" aria-label="{{ __('common.aria_toggle_navigation_menu') }}" :aria-expanded="open.toString()">
                        <span class="material-symbols-outlined text-2xl" aria-hidden="true" :class="{'hidden': open, 'block': !open}">menu</span>
                        <span class="material-symbols-outlined text-2xl" aria-hidden="true" :class="{'block': open, 'hidden': !open}">close</span>
                    </button>
                </div>

                {{-- Mobile Nav Dropdown --}}
                <div x-show="open"
                     x-transition:enter="transition ease-out duration-200"
                     x-transition:enter-start="opacity-0 -translate-y-1"
                     x-transition:enter-end="opacity-100 translate-y-0"
                     x-transition:leave="transition ease-in duration-150"
                     x-transition:leave-start="opacity-100 translate-y-0"
                     x-transition:leave-end="opacity-0 -translate-y-1"
                     @click.away="open = false"
                     class="bg-surface/95 backdrop-blur-md border-b border-outline-variant/15">
                    <div class="px-4 pb-4 space-y-1">
                        @auth
                        {{-- Authenticated mobile nav: plan → dashboard → account. --}}
                        <a href="{{ route('plan.create') }}" wire:navigate
                           class="flex items-center justify-center gap-2 px-4 py-3 mb-1 rounded-xl text-sm font-semibold bg-primary text-on-primary hover:bg-primary/90 transition-colors">
                            <span class="material-symbols-outlined text-lg" aria-hidden="true">add_circle</span>
                            {{ __('plan.action_plan_something') }}
                        </a>
                        <a href="{{ route('dashboard') }}" wire:navigate class="flex items-center gap-3 px-4 py-3 rounded-xl text-sm font-medium {{ request()->routeIs('dashboard') ? 'bg-primary/10 text-primary font-bold' : 'text-on-surface-variant hover:bg-surface-container-high hover:text-primary' }}">
                            <span class="material-symbols-outlined text-lg" aria-hidden="true" {{ request()->routeIs('dashboard') ? 'style="font-variation-settings: \'FILL\' 1"' : '' }}>dashboard</span>
                            {{ __('profile.content_dashboard') }}
                        </a>
                        <a href="{{ route('notifications.index') }}" wire:navigate class="flex items-center gap-3 px-4 py-3 rounded-xl text-sm font-medium {{ request()->routeIs('notifications.*') ? 'bg-primary/10 text-primary font-bold' : 'text-on-surface-variant hover:bg-surface-container-high hover:text-primary' }}">
                            <span class="material-symbols-outlined text-lg" aria-hidden="true" {{ request()->routeIs('notifications.*') ? 'style="font-variation-settings: \'FILL\' 1"' : '' }}>notifications</span>
                            {{ __('notifications.nav_label') }}
                        </a>
                        <a href="{{ route('games.index') }}" wire:navigate class="flex items-center gap-3 px-4 py-3 rounded-xl text-sm font-medium {{ request()->routeIs('games.*') ? 'bg-primary/10 text-primary font-bold' : 'text-on-surface-variant hover:bg-surface-container-high hover:text-primary' }}">
                            <span class="material-symbols-outlined text-lg" aria-hidden="true" {{ request()->routeIs('games.*') ? 'style="font-variation-settings: \'FILL\' 1"' : '' }}>stadium</span>
                            {{ __('games.heading_my_games') }}
                        </a>
                        <a href="{{ route('campaigns.index') }}" wire:navigate class="flex items-center gap-3 px-4 py-3 rounded-xl text-sm font-medium {{ request()->routeIs('campaigns.*') ? 'bg-primary/10 text-primary font-bold' : 'text-on-surface-variant hover:bg-surface-container-high hover:text-primary' }}">
                            <span class="material-symbols-outlined text-lg" aria-hidden="true" {{ request()->routeIs('campaigns.*') ? 'style="font-variation-settings: \'FILL\' 1"' : '' }}>campaign</span>
                            {{ __('campaigns.heading_my_campaigns') }}
                        </a>
                        <a href="{{ route('people') }}" wire:navigate class="flex items-center gap-3 px-4 py-3 rounded-xl text-sm font-medium {{ request()->routeIs('people') ? 'bg-primary/10 text-primary font-bold' : 'text-on-surface-variant hover:bg-surface-container-high hover:text-primary' }}">
                            <span class="material-symbols-outlined text-lg" aria-hidden="true" {{ request()->routeIs('people') ? 'style="font-variation-settings: \'FILL\' 1"' : '' }}>group</span>
                            {{ __('people.content_people') }}
                        </a>
                        @if(Auth::user()?->isGM())
                        <a href="{{ route('gm.workspace') }}" wire:navigate class="flex items-center gap-3 px-4 py-3 rounded-xl text-sm font-medium {{ request()->routeIs('gm.workspace') ? 'bg-primary/10 text-primary font-bold' : 'text-on-surface-variant hover:bg-surface-container-high hover:text-primary' }}">
                            <span class="material-symbols-outlined text-lg" aria-hidden="true" {{ request()->routeIs('gm.workspace') ? 'style="font-variation-settings: \'FILL\' 1"' : '' }}>casino</span>
                            {{ __('gws.title_gm_workspace') }}
                        </a>
                        @endif
                        <a href="{{ route('billing.portal') }}" wire:navigate class="flex items-center gap-3 px-4 py-3 rounded-xl text-sm font-medium {{ request()->routeIs('billing.*') ? 'bg-primary/10 text-primary font-bold' : 'text-on-surface-variant hover:bg-surface-container-high hover:text-primary' }}">
                            <span class="material-symbols-outlined text-lg" aria-hidden="true" {{ request()->routeIs('billing.*') ? 'style="font-variation-settings: \'FILL\' 1"' : '' }}>account_balance_wallet</span>
                            {{ __('billing.content_billing') }}
                        </a>

                        {{-- Separator: account actions --}}
                        <div class="border-t border-outline-variant/15 my-2"></div>

                        <a href="{{ route('profile.show') }}" wire:navigate class="flex items-center gap-3 px-4 py-3 rounded-xl text-sm font-medium {{ request()->routeIs('profile.*') ? 'bg-primary/10 text-primary font-bold' : 'text-on-surface-variant hover:bg-surface-container-high hover:text-primary' }}">
                            <span class="material-symbols-outlined text-lg" aria-hidden="true" {{ request()->routeIs('profile.*') ? 'style="font-variation-settings: \'FILL\' 1"' : '' }}>person</span>
                            {{ __('profile.content_profile') }}
                        </a>
                        <a href="{{ route('settings.show') }}" wire:navigate class="flex items-center gap-3 px-4 py-3 rounded-xl text-sm font-medium {{ request()->routeIs('settings.*') ? 'bg-primary/10 text-primary font-bold' : 'text-on-surface-variant hover:bg-surface-container-high hover:text-primary' }}">
                            <span class="material-symbols-outlined text-lg" aria-hidden="true" {{ request()->routeIs('settings.*') ? 'style="font-variation-settings: \'FILL\' 1"' : '' }}>settings</span>
                            {{ __('profile.content_settings') }}
                        </a>
                        <form method="POST" action="{{ route('logout') }}" class="mt-1">
                            @csrf
                            <button type="submit" class="flex items-center gap-3 w-full px-4 py-3 rounded-xl text-sm font-medium text-on-surface-variant hover:bg-surface-container-high hover:text-primary transition-colors">
                                <span class="material-symbols-outlined text-lg" aria-hidden="true">logout</span>
                                {{ __('auth.content_log_out') }}
                            </button>
                        </form>
                        @else
                        {{-- Guest mobile nav: sign-up / log-in CTAs + a path back
                             into public discovery (M066/S06/T03) so guests on
                             app-layout pages never hit a dead sidebar. --}}
                        <a href="{{ route('login') }}" wire:navigate
                           class="flex items-center justify-center gap-2 px-4 py-3 mb-1 rounded-xl text-sm font-semibold bg-primary text-on-primary hover:bg-primary/90 transition-colors">
                            <span class="material-symbols-outlined text-lg" aria-hidden="true">person_add</span>
                            {{ __('auth.content_sign_up') }}
                        </a>
                        <a href="{{ route('login') }}" wire:navigate class="flex items-center gap-3 px-4 py-3 rounded-xl text-sm font-semibold text-primary border border-primary/30 hover:bg-primary/5 transition-colors">
                            <span class="material-symbols-outlined text-lg" aria-hidden="true">login</span>
                            {{ __('auth.content_log_in') }}
                        </a>

                        {{-- Public discovery links (guest back-paths) --}}
                        <div class="border-t border-outline-variant/15 my-2"></div>
                        <a href="{{ route('discover') }}" wire:navigate class="flex items-center gap-3 px-4 py-3 rounded-xl text-sm font-medium {{ request()->routeIs('discover') ? 'bg-primary/10 text-primary font-bold' : 'text-on-surface-variant hover:bg-surface-container-high hover:text-primary' }}">
                            <span class="material-symbols-outlined text-lg" aria-hidden="true" {{ request()->routeIs('discover') ? "style=\"font-variation-settings: 'FILL' 1\"" : '' }}>explore</span>
                            {{ __('discovery.action_discover') }}
                        </a>
                        <a href="{{ route('gm.directory') }}" wire:navigate class="flex items-center gap-3 px-4 py-3 rounded-xl text-sm font-medium {{ request()->routeIs('gm.directory') ? 'bg-primary/10 text-primary font-bold' : 'text-on-surface-variant hover:bg-surface-container-high hover:text-primary' }}">
                            <span class="material-symbols-outlined text-lg" aria-hidden="true" {{ request()->routeIs('gm.directory') ? "style=\"font-variation-settings: 'FILL' 1\"" : '' }}>casino</span>
                            {{ __('profile.nav_gm_directory') }}
                        </a>
                        <a href="{{ route('events.index') }}" wire:navigate class="flex items-center gap-3 px-4 py-3 rounded-xl text-sm font-medium {{ request()->routeIs('events.*') ? 'bg-primary/10 text-primary font-bold' : 'text-on-surface-variant hover:bg-surface-container-high hover:text-primary' }}">
                            <span class="material-symbols-outlined text-lg" aria-hidden="true" {{ request()->routeIs('events.*') ? "style=\"font-variation-settings: 'FILL' 1\"" : '' }}>event</span>
                            {{ __('events.content_events') }}
                        </a>
                        <a href="{{ route('venues.directory') }}" wire:navigate class="flex items-center gap-3 px-4 py-3 rounded-xl text-sm font-medium {{ request()->routeIs('venues.*') ? 'bg-primary/10 text-primary font-bold' : 'text-on-surface-variant hover:bg-surface-container-high hover:text-primary' }}">
                            <span class="material-symbols-outlined text-lg" aria-hidden="true" {{ request()->routeIs('venues.*') ? "style=\"font-variation-settings: 'FILL' 1\"" : '' }}>storefront</span>
                            {{ __('venues.nav_venue_directory') }}
                        </a>
                        @endauth

                        {{-- Cookie settings (public — shown to guests and members) --}}
                        <button type="button" onclick="if(window.laravelCookieConsent)window.laravelCookieConsent.showCookieDialog()" class="js-cookie-consent-settings flex items-center gap-3 w-full px-4 py-3 rounded-xl text-sm font-medium text-on-surface-variant hover:bg-surface-container-high hover:text-primary transition-colors">
                            <span class="material-symbols-outlined text-lg" aria-hidden="true">cookie</span>
                            {{ __('common.nav_cookie_settings') }}
                        </button>

                        {{-- Utility row: language + theme --}}
                        <div class="pt-3 mt-2 border-t border-outline-variant/15 flex items-center justify-between">
                            @php
                                $mobileOtherLocale = app()->getLocale() === 'en' ? 'de' : 'en';
                                $mobileLocaleLabel = app()->getLocale() === 'en' ? 'Deutsch' : 'English';
                                $mobileSegments = explode('/', request()->path(), 2);
                                $mobileRedirectPath = '/' . $mobileOtherLocale . '/' . ($mobileSegments[1] ?? '');
                            @endphp
                            <a href="{{ route('locale.switch', ['locale' => $mobileOtherLocale, 'redirect' => $mobileRedirectPath]) }}" class="inline-flex items-center gap-1.5 text-sm text-on-surface-variant hover:text-primary transition-colors" aria-label="{{ $mobileLocaleLabel }}">
                                <span class="material-symbols-outlined text-lg" aria-hidden="true">translate</span>
                                <span class="font-medium">{{ strtoupper($mobileOtherLocale) }}</span>
                            </a>
                            <x-theme-toggle size="small" />
                        </div>
                    </div>
                </div>
            </div>

            {{-- ============================================================ --}}
            {{-- Main layout: Sidebar + Content                              --}}
            {{-- ============================================================ --}}
            <div class="flex flex-1">

                {{-- ======================================================== --}}
                {{-- Sidebar (Desktop) — surface_container_low bg             --}}
                {{-- ======================================================== --}}
                <aside class="hidden lg:flex lg:flex-col lg:w-64 bg-surface-container-low border-r border-outline-variant/15 min-h-screen sticky top-0 h-screen overflow-y-auto">

                    {{-- Logo area --}}
                    <div class="flex items-center h-16 px-6 border-b border-outline-variant/15">
                        <a href="{{ route('home') }}" wire:navigate class="flex items-center gap-2">
                            @include('partials.logo', ['class' => 'h-10 w-auto'])
                        </a>
                    </div>

                    {{-- Navigation --}}
                    <nav class="flex-1 px-3 py-6 space-y-1" aria-label="{{ __('common.aria_main_navigation') }}">
                        @auth
                        {{-- Primary CTA: Plan something --}}
                        <a href="{{ route('plan.create') }}" wire:navigate
                           class="flex items-center justify-center gap-2 px-4 py-3 mb-2 rounded-xl text-sm font-semibold bg-primary text-on-primary hover:bg-primary/90 transition-all duration-200 shadow-sm">
                            <span class="material-symbols-outlined text-lg" aria-hidden="true">add_circle</span>
                            {{ __('plan.action_plan_something') }}
                        </a>

                        {{-- Primary navigation items --}}
                        <a href="{{ route('dashboard') }}" wire:navigate class="flex items-center gap-3 px-4 py-3 rounded-xl text-sm transition-all duration-200 {{ request()->routeIs('dashboard') ? 'bg-surface-container-lowest text-primary font-bold' : 'text-on-surface-variant hover:bg-surface-container-high hover:text-primary font-medium' }}">
                            <span class="material-symbols-outlined text-lg" aria-hidden="true" {{ request()->routeIs('dashboard') ? 'style="font-variation-settings: \'FILL\' 1"' : '' }}>dashboard</span>
                            {{ __('profile.content_dashboard') }}
                        </a>

                        {{-- Notifications bell (auth-only: mount() calls
                             authenticatedUser(), non-nullable by design; the
                             whole nav is @auth-guarded below). --}}
                        <livewire:notifications.notification-bell />

                        <a href="{{ route('games.index') }}" wire:navigate class="flex items-center gap-3 px-4 py-3 rounded-xl text-sm transition-all duration-200 {{ request()->routeIs('games.*') ? 'bg-surface-container-lowest text-primary font-bold' : 'text-on-surface-variant hover:bg-surface-container-high hover:text-primary font-medium' }}">
                            <span class="material-symbols-outlined text-lg" aria-hidden="true" {{ request()->routeIs('games.*') ? 'style="font-variation-settings: \'FILL\' 1"' : '' }}>stadium</span>
                            {{ __('games.heading_my_games') }}
                        </a>

                        <a href="{{ route('campaigns.index') }}" wire:navigate class="flex items-center gap-3 px-4 py-3 rounded-xl text-sm transition-all duration-200 {{ request()->routeIs('campaigns.*') ? 'bg-surface-container-lowest text-primary font-bold' : 'text-on-surface-variant hover:bg-surface-container-high hover:text-primary font-medium' }}">
                            <span class="material-symbols-outlined text-lg" aria-hidden="true" {{ request()->routeIs('campaigns.*') ? 'style="font-variation-settings: \'FILL\' 1"' : '' }}>campaign</span>
                            {{ __('campaigns.heading_my_campaigns') }}
                        </a>

                        <a href="{{ route('people') }}" wire:navigate class="flex items-center gap-3 px-4 py-3 rounded-xl text-sm transition-all duration-200 {{ request()->routeIs('people') ? 'bg-surface-container-lowest text-primary font-bold' : 'text-on-surface-variant hover:bg-surface-container-high hover:text-primary font-medium' }}">
                            <span class="material-symbols-outlined text-lg" aria-hidden="true" {{ request()->routeIs('people') ? 'style="font-variation-settings: \'FILL\' 1"' : '' }}>group</span>
                            {{ __('people.content_people') }}
                        </a>

                        {{-- Divider before GM / account section --}}
                        <div class="pt-4 mt-4 border-t border-outline-variant/15"></div>

                        @if(Auth::user()?->isGM())
                        <a href="{{ route('gm.workspace') }}" wire:navigate class="flex items-center gap-3 px-4 py-3 rounded-xl text-sm transition-all duration-200 {{ request()->routeIs('gm.workspace') ? 'bg-surface-container-lowest text-primary font-bold' : 'text-on-surface-variant hover:bg-surface-container-high hover:text-primary font-medium' }}">
                            <span class="material-symbols-outlined text-lg" aria-hidden="true" {{ request()->routeIs('gm.workspace') ? 'style="font-variation-settings: \'FILL\' 1"' : '' }}>casino</span>
                            {{ __('gws.title_gm_workspace') }}
                        </a>
                        @endif

                        <a href="{{ route('billing.portal') }}" wire:navigate class="flex items-center gap-3 px-4 py-3 rounded-xl text-sm transition-all duration-200 {{ request()->routeIs('billing.*') ? 'bg-surface-container-lowest text-primary font-bold' : 'text-on-surface-variant hover:bg-surface-container-high hover:text-primary font-medium' }}">
                            <span class="material-symbols-outlined text-lg" aria-hidden="true" {{ request()->routeIs('billing.*') ? 'style="font-variation-settings: \'FILL\' 1"' : '' }}>account_balance_wallet</span>
                            {{ __('billing.content_billing') }}
                        </a>
                        @else
                        {{-- Guest nav CTAs (public pages share this layout) --}}
                        <a href="{{ route('login') }}" wire:navigate class="flex items-center justify-center gap-2 px-4 py-3 mb-2 rounded-xl text-sm font-semibold bg-primary text-on-primary hover:bg-primary/90 transition-all duration-200 shadow-sm">
                            <span class="material-symbols-outlined text-lg" aria-hidden="true">person_add</span>
                            {{ __('auth.content_sign_up') }}
                        </a>
                        <a href="{{ route('login') }}" wire:navigate class="flex items-center justify-center gap-2 px-4 py-3 mb-2 rounded-xl text-sm font-semibold text-primary border border-primary/30 hover:bg-primary/5 transition-all duration-200">
                            <span class="material-symbols-outlined text-lg" aria-hidden="true">login</span>
                            {{ __('auth.content_log_in') }}
                        </a>

                        {{-- Divider before public discovery back-paths (M066/S06/T03):
                             guests on app-layout pages get a path back into the
                             public site instead of a dead sidebar. --}}
                        <div class="pt-4 mt-4 border-t border-outline-variant/15"></div>

                        <a href="{{ route('discover') }}" wire:navigate class="flex items-center gap-3 px-4 py-3 rounded-xl text-sm transition-all duration-200 {{ request()->routeIs('discover') ? 'bg-surface-container-lowest text-primary font-bold' : 'text-on-surface-variant hover:bg-surface-container-high hover:text-primary font-medium' }}">
                            <span class="material-symbols-outlined text-lg" aria-hidden="true" {{ request()->routeIs('discover') ? "style=\"font-variation-settings: 'FILL' 1\"" : '' }}>explore</span>
                            {{ __('discovery.action_discover') }}
                        </a>
                        <a href="{{ route('gm.directory') }}" wire:navigate class="flex items-center gap-3 px-4 py-3 rounded-xl text-sm transition-all duration-200 {{ request()->routeIs('gm.directory') ? 'bg-surface-container-lowest text-primary font-bold' : 'text-on-surface-variant hover:bg-surface-container-high hover:text-primary font-medium' }}">
                            <span class="material-symbols-outlined text-lg" aria-hidden="true" {{ request()->routeIs('gm.directory') ? "style=\"font-variation-settings: 'FILL' 1\"" : '' }}>casino</span>
                            {{ __('profile.nav_gm_directory') }}
                        </a>
                        <a href="{{ route('events.index') }}" wire:navigate class="flex items-center gap-3 px-4 py-3 rounded-xl text-sm transition-all duration-200 {{ request()->routeIs('events.*') ? 'bg-surface-container-lowest text-primary font-bold' : 'text-on-surface-variant hover:bg-surface-container-high hover:text-primary font-medium' }}">
                            <span class="material-symbols-outlined text-lg" aria-hidden="true" {{ request()->routeIs('events.*') ? "style=\"font-variation-settings: 'FILL' 1\"" : '' }}>event</span>
                            {{ __('events.content_events') }}
                        </a>
                        <a href="{{ route('venues.directory') }}" wire:navigate class="flex items-center gap-3 px-4 py-3 rounded-xl text-sm transition-all duration-200 {{ request()->routeIs('venues.*') ? 'bg-surface-container-lowest text-primary font-bold' : 'text-on-surface-variant hover:bg-surface-container-high hover:text-primary font-medium' }}">
                            <span class="material-symbols-outlined text-lg" aria-hidden="true" {{ request()->routeIs('venues.*') ? "style=\"font-variation-settings: 'FILL' 1\"" : '' }}>storefront</span>
                            {{ __('venues.nav_venue_directory') }}
                        </a>
                        @endauth
                    </nav>

                    {{-- Account card at sidebar bottom --}}
                    @php
                        $otherLocale = app()->getLocale() === 'en' ? 'de' : 'en';
                        $localeLabel = app()->getLocale() === 'en' ? 'Deutsch' : 'English';
                        // Build redirect path in the TARGET locale so LocaleController accepts it.
                        // request()->path() returns "en/dashboard" — swap the locale segment.
                        $segments = explode('/', request()->path(), 2);
                        $redirectPath = '/' . $otherLocale . '/' . ($segments[1] ?? '');
                    @endphp
                    <div class="border-t border-outline-variant/15 p-4 mt-auto">
                        @auth
                        {{-- User identity --}}
                        <a href="{{ route('profile.show') }}" wire:navigate class="flex items-center gap-3 group">
                            <x-user-avatar :user="Auth::user()" size="w-9 h-9" text-size="text-sm" />
                            <div class="flex-1 min-w-0">
                                <p class="text-sm font-medium text-on-surface truncate group-hover:text-primary transition-colors" data-ph-mask>{{ Auth::user()->name }}</p>
                                <p class="text-xs text-on-surface-variant truncate" data-ph-mask>{{ Auth::user()->email }}</p>
                            </div>
                        </a>

                        {{-- Icon button row --}}
                        <div class="mt-3 flex items-center gap-1">
                            <a href="{{ route('profile.show') }}" wire:navigate
                               title="{{ __('profile.content_profile') }}"
                               class="inline-flex items-center justify-center w-8 h-8 rounded-lg text-on-surface-variant hover:bg-surface-container-high hover:text-primary transition-colors {{ request()->routeIs('profile.*') ? 'bg-surface-container-high text-primary' : '' }}"
                               aria-label="{{ __('profile.content_profile') }}">
                                <span class="material-symbols-outlined text-[18px]" aria-hidden="true">person</span>
                            </a>
                            <a href="{{ route('settings.show') }}" wire:navigate
                               title="{{ __('profile.content_settings') }}"
                               class="inline-flex items-center justify-center w-8 h-8 rounded-lg text-on-surface-variant hover:bg-surface-container-high hover:text-primary transition-colors {{ request()->routeIs('settings.*') ? 'bg-surface-container-high text-primary' : '' }}"
                               aria-label="{{ __('profile.content_settings') }}">
                                <span class="material-symbols-outlined text-[18px]" aria-hidden="true">settings</span>
                            </a>
                            <a href="{{ route('locale.switch', ['locale' => $otherLocale, 'redirect' => $redirectPath]) }}"
                               title="{{ $localeLabel }}"
                               class="inline-flex items-center justify-center w-8 h-8 rounded-lg text-on-surface-variant hover:bg-surface-container-high hover:text-primary transition-colors"
                               aria-label="{{ $localeLabel }}">
                                <span class="material-symbols-outlined text-[18px]" aria-hidden="true">translate</span>
                            </a>
                            <button type="button" onclick="if(window.laravelCookieConsent)window.laravelCookieConsent.showCookieDialog()"
                                    title="{{ __('common.nav_cookie_settings') }}"
                                    class="js-cookie-consent-settings inline-flex items-center justify-center w-8 h-8 rounded-lg text-on-surface-variant hover:bg-surface-container-high hover:text-primary transition-colors cursor-pointer"
                                    aria-label="{{ __('common.nav_cookie_settings') }}">
                                <span class="material-symbols-outlined text-[18px]" aria-hidden="true">cookie</span>
                            </button>

                            <div class="flex-1"></div>

                            <x-theme-toggle size="small" />

                            <form method="POST" action="{{ route('logout') }}" class="inline-flex">
                                @csrf
                                <button type="submit"
                                        title="{{ __('auth.content_log_out') }}"
                                        class="inline-flex items-center justify-center w-8 h-8 rounded-lg text-on-surface-variant hover:bg-error/10 hover:text-error transition-colors"
                                        aria-label="{{ __('auth.content_log_out') }}">
                                    <span class="material-symbols-outlined text-[18px]" aria-hidden="true">logout</span>
                                </button>
                            </form>
                        </div>
                        @else
                        {{-- Guest utility row (locale + cookie + theme) --}}
                        <div class="flex items-center gap-1 mb-3">
                            <a href="{{ route('locale.switch', ['locale' => $otherLocale, 'redirect' => $redirectPath]) }}"
                               title="{{ $localeLabel }}"
                               class="inline-flex items-center justify-center w-8 h-8 rounded-lg text-on-surface-variant hover:bg-surface-container-high hover:text-primary transition-colors"
                               aria-label="{{ $localeLabel }}">
                                <span class="material-symbols-outlined text-[18px]" aria-hidden="true">translate</span>
                            </a>
                            <button type="button" onclick="if(window.laravelCookieConsent)window.laravelCookieConsent.showCookieDialog()"
                                    title="{{ __('common.nav_cookie_settings') }}"
                                    class="js-cookie-consent-settings inline-flex items-center justify-center w-8 h-8 rounded-lg text-on-surface-variant hover:bg-surface-container-high hover:text-primary transition-colors cursor-pointer"
                                    aria-label="{{ __('common.nav_cookie_settings') }}">
                                <span class="material-symbols-outlined text-[18px]" aria-hidden="true">cookie</span>
                            </button>
                            <div class="flex-1"></div>
                            <x-theme-toggle size="small" />
                        </div>

                        {{-- Guest auth CTAs --}}
                        <div class="space-y-2">
                            <a href="{{ route('login') }}" wire:navigate
                               class="flex items-center justify-center gap-2 px-4 py-2.5 rounded-xl text-sm font-semibold text-primary border border-primary/30 hover:bg-primary/5 transition-colors">
                                <span class="material-symbols-outlined text-lg" aria-hidden="true">login</span>
                                {{ __('auth.content_log_in') }}
                            </a>
                            <a href="{{ route('login') }}" wire:navigate
                               class="flex items-center justify-center gap-2 px-4 py-2.5 rounded-xl text-sm font-semibold bg-primary text-on-primary hover:bg-primary/90 transition-colors shadow-sm">
                                <span class="material-symbols-outlined text-lg" aria-hidden="true">person_add</span>
                                {{ __('auth.content_sign_up') }}
                            </a>
                        </div>
                        @endauth
                    </div>
                </aside>

                {{-- ======================================================== --}}
                {{-- Main Content Area                                        --}}
                {{-- ======================================================== --}}
                <div class="flex-1 flex flex-col min-w-0">

                    {{-- Top Bar (Desktop) --}}
                    <header class="hidden lg:flex h-16 bg-surface border-b border-outline-variant/15 items-center px-6 sticky top-0 z-40">
                        <div class="flex items-center">
                            @hasSection('title')
                                <h1 class="font-heading text-lg font-semibold text-on-surface tracking-tight">
                                    @yield('title')
                                </h1>
                            @elseif(isset($header))
                                <h2 class="font-heading text-lg font-semibold text-on-surface tracking-tight">
                                    {{ $header }}
                                </h2>
                            @else
                                <h1 class="font-heading text-lg font-semibold text-on-surface tracking-tight">{{ __('profile.content_dashboard') }}</h1>
                            @endif
                        </div>
                    </header>

                    {{-- Discord default-shift notice (M080/S05, D282 companion):
                         one-shot banner flashed by OAuthController when linking
                         Discord re-points the notification defaults (Discord DMs
                         on for actionable categories, urgency-tier email off).
                         Rendered at layout level because the post-link landing
                         page varies (profile, onboarding, dashboard, game join
                         target); the copy resolves here so it follows the
                         landing page's locale. --}}
                    @if (session()->has('discord_default_shift_notice'))
                        <div class="px-6 py-4 bg-primary-container border-b border-outline-variant/15" role="status" aria-live="polite">
                            <div class="max-w-4xl mx-auto flex items-start gap-3">
                                <span class="material-symbols-outlined text-xl text-on-primary-container shrink-0" aria-hidden="true">notifications_active</span>
                                <p class="text-sm leading-relaxed text-on-primary-container">
                                    {{ __('notifications.flash_discord_link_default_shift') }}
                                    <a href="{{ route('settings.show', app()->getLocale()) }}#notifications"
                                       class="ml-2 font-semibold underline underline-offset-4 hover:no-underline whitespace-nowrap">
                                        {{ __('notifications.action_discord_notification_settings') }}
                                    </a>
                                </p>
                            </div>
                        </div>
                    @endif

                    {{-- Page Content --}}
                    <main id="main-content" class="flex-1 p-6">
                        {{ $slot }}
                    </main>

                    {{-- OpenStreetMap attribution (M086/S09/T03, D360): signed-in pages render
                         geocoding-derived venue text and distances, so the credit must reach
                         them too. It rides the shared component the public footer and the
                         onboarding layout render as well (components/osm-attribution) — one
                         source for all three layouts.
                         No Auth::user() here: this layout also renders for guests at
                         /charter/{uuid}. --}}
                    <footer class="mt-auto border-t border-outline-variant/15 px-6 py-3 text-xs text-on-surface-variant">
                        <x-osm-attribution />
                    </footer>
                </div>
            </div>
        </div>
        {{-- Offline indicator (no server round-trips) --}}
        <x-offline-indicator />

        {{-- Policy update notice for authenticated users --}}
        @auth
            <livewire:policy-update-notice />
        @endauth

        {{-- PWA Install Prompt (only for authenticated + eligible users) --}}
        @auth
            {{-- $pwaEligible comes from the layouts.app view composer (AppServiceProvider) — no service location in views. --}}
            <x-pwa-install-prompt :eligible="$pwaEligible" />
        @endauth
    </body>
</html>
