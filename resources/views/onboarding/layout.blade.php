<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>{{ config('app.name', config('company.display_name')) }} — {{ __('profile.content_complete_your_profile') }}</title>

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

        {{-- Livewire config only — the Livewire + Alpine runtime itself is bundled through Vite (resources/js/app.js), and asset injection is off (config/livewire.php). The config must execute before app.js runs, or the bundled runtime starts Livewire itself on DOMContentLoaded, a second time after app.js's own Livewire.start(): Alpine boots twice, dies with "Cannot redefine property: $persist", and every wire:click on this screen is dead (Skip and Confirm included — caught by e2e/onboarding.spec.ts). The same line, for the same reason, as layouts/app.blade.php and public-layout.blade.php. --}}
        @livewireScriptConfig

        {{-- Scripts --}}
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="font-body text-on-surface antialiased">
        <div class="min-h-screen flex flex-col items-center justify-center bg-surface px-4">
            <div class="w-full max-w-lg">
                {{-- Logo --}}
                <div class="text-center mb-8">
                    <a href="/" wire:navigate class="inline-flex items-center gap-2">
                        @include('partials.logo', ['class' => 'h-10 w-auto'])
                    </a>
                    <p class="mt-2 text-sm text-on-surface-variant">{{ __('profile.field_complete_your_profile_to_get_started') }}</p>
                </div>

                {{-- Content --}}
                {{ $slot }}

                {{-- OpenStreetMap attribution (M086/S09/T05, D360): the AreaPicker this
                     screen mounts shows Nominatim-derived city and district text, so the
                     credit must reach it too. The same shared component that
                     components/public-layout and layouts.app render — one source for
                     all three layouts. --}}
                <footer class="mt-8 text-center text-xs text-on-surface-variant">
                    <x-osm-attribution />
                </footer>
            </div>
        </div>
    </body>
</html>
