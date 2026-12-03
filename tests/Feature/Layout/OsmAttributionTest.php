<?php

use App\Models\User;
use Filament\Facades\Filament;
use Spatie\Permission\PermissionRegistrar;

use function Pest\Laravel\get;

// ── OpenStreetMap attribution + the Nominatim privacy paragraph ────────
//
// D360 / R121: the public Nominatim server may only be used with visible
// OpenStreetMap attribution wherever geocoding-derived data is shown, and
// the privacy page must describe every use. Four surfaces —
// components/public-layout (public pages), layouts.app (signed-in pages and
// the public charter view), onboarding/layout (the onboarding area screen)
// and the Filament back office (AdminPanelProvider's panels::footer hook,
// which fronts LocationResource's geocoding-derived venue data) — render
// the shared components/osm-attribution component, so the credit line has
// one source and every page inherits it: the venue directory and the home
// page's nearby section (the surfaces that actually call the geocoder) as
// well as the signed-in pages, the onboarding screen and the back office
// that show geocoding-derived text and distances.
//
// Expectations resolve the same lang keys the pages render (K004), so a
// copy edit never breaks the pin — only a dropped link or a removed key
// does. The copyright URL is an OpenStreetMap constant, not copy.

/**
 * The complete anchor that carries the OpenStreetMap copyright link, or
 * an empty string when the page has none.
 */
function osmAttributionAnchor(string $html): string
{
    preg_match('/<a\b[^>]*href="https:\/\/www\.openstreetmap\.org\/copyright"[^>]*>.*?<\/a>/s', $html, $matches);

    return $matches[0] ?? '';
}

it('shows the OpenStreetMap credit in the footer of public pages', function (string $routeName) {
    $response = get(route($routeName, 'en'));

    $response->assertOk()
        ->assertSeeInOrder(['<footer', __('common.content_attribution_osm', [], 'en'), '</footer>'], false);

    $anchor = osmAttributionAnchor($response->getContent());

    expect($anchor)
        ->not->toBe('')
        ->toContain('rel="noopener"')
        ->toContain(e(__('common.content_attribution_osm', [], 'en')));
})->with([
    'home page' => 'home',
    'venue directory' => 'venues.directory',
    'discover' => 'discover',
]);

// Livewire::test() renders only the component, never its layout (see
// AppLayoutGuestTest), so the signed-in cases go through a real HTTP
// request. The dashboard needs a verified member with a complete profile;
// teams needs the complete profile alone.
it('shows the OpenStreetMap credit in the footer of signed-in pages', function (string $path, string $locale) {
    $user = User::factory()->create([
        'profile_complete' => true,
        'email_verified_at' => now(),
    ]);

    $response = $this->actingAs($user)->get($path);

    $response->assertOk()
        ->assertSeeInOrder(['<footer', __('common.content_attribution_osm', [], $locale), '</footer>'], false);

    $html = $response->getContent();

    expect(osmAttributionAnchor($html))
        ->not->toBe('')
        ->toContain('rel="noopener"')
        ->toContain(e(__('common.content_attribution_osm', [], $locale)));

    // Exactly one credit per page: no signed-in page renders the copyright
    // link in its own content, so the layout footer is the only occurrence.
    expect(substr_count($html, 'https://www.openstreetmap.org/copyright'))->toBe(1);
})->with([
    'teams, en' => ['/en/teams', 'en'],
    'dashboard, en' => ['/en/dashboard', 'en'],
    'teams, de' => ['/de/teams', 'de'],
]);

// The onboarding area screen has its own standalone full-page layout
// (onboarding.layout, no site chrome), so the credit has to be rendered
// there as well: the AreaPicker it mounts shows Nominatim-derived city and
// district text. The route group is auth + not.disabled with the profile NOT
// complete — a complete profile is redirected away — and needs no verified
// email, so the plainest factory member is the right shape here.
it('shows the OpenStreetMap credit on the onboarding area screen', function (string $path, string $locale) {
    $user = User::factory()->create(['profile_complete' => false]);

    $response = $this->actingAs($user)->get($path);

    $response->assertOk()
        ->assertSeeInOrder(['<footer', __('common.content_attribution_osm', [], $locale), '</footer>'], false);

    $html = $response->getContent();

    expect(osmAttributionAnchor($html))
        ->not->toBe('')
        ->toContain('rel="noopener"')
        ->toContain(e(__('common.content_attribution_osm', [], $locale)));

    // Exactly one credit per page: the screen's own content carries no
    // copyright link, so the layout footer is the only occurrence.
    expect(substr_count($html, 'https://www.openstreetmap.org/copyright'))->toBe(1);
})->with([
    'onboarding, en' => ['/en/onboarding', 'en'],
    'onboarding, de' => ['/de/onboarding', 'de'],
]);

// The Filament back office shows geocoding-derived venue data to staff
// (LocationResource: name, address, coordinates, osm_identity) without any
// app-layout chrome, so the panel provider renders the shared component in
// its panels::footer hook. Livewire::test() never renders the panel layout
// (same limitation as above), so this case is a real HTTP GET of the admin
// dashboard as a Platform Admin (auth pattern from AdminPanelLivewireAssetsTest).
it('shows the OpenStreetMap credit in the Filament back-office footer', function () {
    seedRoles();
    setPermissionsTeamId(null);
    app()[PermissionRegistrar::class]->forgetCachedPermissions();

    $admin = User::factory()->create();
    $admin->assignRole('Platform Admin');
    $admin->unsetRelations();
    Filament::setCurrentPanel('admin');

    $response = $this->actingAs($admin)->get('/admin');

    $response->assertOk();

    $html = $response->getContent();

    expect(osmAttributionAnchor($html))
        ->not->toBe('')
        ->toContain('rel="noopener"')
        ->toContain(e(__('common.content_attribution_osm', [], 'en')));

    // Exactly one credit per page: no admin page or widget renders the
    // copyright link in its own content, so the panel footer is the only
    // occurrence.
    expect(substr_count($html, 'https://www.openstreetmap.org/copyright'))->toBe(1);
});

it('describes every Nominatim use on the privacy page in each locale', function (string $locale) {
    app()->setLocale($locale);

    get("/{$locale}/privacy")
        ->assertOk()
        ->assertSee(__('privacy.heading_third_nominatim', [], $locale))
        ->assertSee(__('privacy.content_third_nominatim_body', [], $locale));
})->with(['en', 'de']);
