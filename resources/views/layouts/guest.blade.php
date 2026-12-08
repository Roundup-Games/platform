<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        {{-- CSRF Token --}}
        <meta name="csrf-token" content="{{ csrf_token() }}">

        {{-- PostHog Analytics meta tags (shared partial for consistent config/exclusion logic) --}}
        @include('partials.posthog-meta')

        <title>{{ config('app.name', config('company.display_name')) }}</title>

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
            /* Critical background fallback — prevents white flash before CSS loads */
            body { background-color: #fbf9f1; }
            .dark body { background-color: #1b1c17; }
        </style>

        {{-- Fonts: self-hosted Inter (body) + Noto Serif (headings) + Material Symbols (icons) via @font-face in app.css --}}
        {{-- Material Symbols is subset to project icons — rebuild with build-tools/subset-icons.sh --}}
        {{-- Preload critical fonts (same as public-layout) — see app layout note. --}}
        <link rel="preload" href="/fonts/inter-latin-var.woff2" as="font" type="font/woff2" crossorigin>
        <link rel="preload" href="/fonts/noto-serif-latin-var.woff2" as="font" type="font/woff2" crossorigin>

        {{-- Scripts. Livewire's config comes first, as in every other layout: the
             Livewire bundled in app.js starts itself when a page gives it no
             config, and app.js starts it as well. A second start registers its
             Alpine plugins again, and the second registration of $persist throws
             on every load of the page (the sign-in page, until 2026-12-08). --}}
        @livewireScriptConfig
        @vite(['resources/css/app.css', 'resources/js/app.js'])
        @include('partials.posthog-script')
    </head>
    <body class="font-body text-on-surface antialiased">
        <div class="min-h-screen flex flex-col sm:justify-center items-center pt-6 sm:pt-0 bg-surface">
            {{-- Brand Header --}}
            <div class="mb-2">
                <a href="/" wire:navigate class="flex items-center gap-2">
                    @include('partials.logo', ['class' => 'h-14 w-auto'])
                </a>
            </div>

            {{-- Auth Card — surface_container_lowest bg, editorial shadow, xl+ rounded --}}
            <div class="w-full sm:max-w-lg mt-4 px-8 py-6 bg-surface-container-lowest editorial-shadow overflow-hidden sm:rounded-2xl border border-outline-variant/15">
                {{ $slot }}
            </div>

            {{-- Footer --}}
            <p class="mt-6 text-xs text-on-surface-variant">&copy; {{ date('Y') }} {{ config('company.display_name') }}. {{ __('pages.content_all_rights_reserved') }}</p>

            {{-- Locale switcher: share links are locale-prefixed, so a
                 visitor can land on the sign-in page in the wrong language.
                 Same segmented shape as the account popover. --}}
            @php
                $guestOtherLocale = app()->getLocale() === 'en' ? 'de' : 'en';
                $guestSegments = explode('/', request()->path(), 2);
                $guestRedirectPath = '/'.$guestOtherLocale.'/'.($guestSegments[1] ?? '');
            @endphp
            <div class="mt-4 inline-flex items-center gap-0.5 rounded-full border border-outline-variant/35 bg-surface-container-high p-[3px]"
                 role="group"
                 aria-label="{{ __('common.content_language') }}">
                @foreach (['en' => 'EN', 'de' => 'DE'] as $guestLocaleCode => $guestLocaleLabel)
                    <a href="{{ route('locale.switch', ['locale' => $guestLocaleCode, 'redirect' => '/'.$guestLocaleCode.'/'.($guestSegments[1] ?? '')]) }}"
                       aria-pressed="{{ app()->getLocale() === $guestLocaleCode ? 'true' : 'false' }}"
                       class="flex h-7 items-center rounded-full px-3 text-xs font-semibold text-on-surface-variant transition-colors hover:text-on-surface aria-pressed:bg-primary aria-pressed:text-on-primary{{ app()->getLocale() === $guestLocaleCode ? ' pointer-events-none' : '' }}">
                        {{ $guestLocaleLabel }}
                    </a>
                @endforeach
            </div>
        </div>
    </body>
</html>
