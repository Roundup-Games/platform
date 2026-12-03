{{-- OpenStreetMap attribution (M086/S01/T03, D360): the Nominatim usage policy
    requires visible credit wherever geocoding-derived data is shown. Four
    surfaces render this component — components/public-layout (public pages),
    layouts.app (signed-in pages and the public charter view),
    onboarding/layout (the onboarding area screen) and the Filament back
    office's panels::footer hook (AdminPanelProvider, staff-only venue data) —
    so the credit has one source and every page inherits it. --}}
<a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener" class="inline-flex items-center min-h-6 hover:text-primary transition-colors">{{ __('common.content_attribution_osm') }}</a>
