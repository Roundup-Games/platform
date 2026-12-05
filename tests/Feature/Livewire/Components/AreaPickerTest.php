<?php

use App\Livewire\Components\AreaPicker;
use App\Models\City;
use App\Models\CityCell;
use App\Models\User;
use App\Services\Geohash;
use App\Services\HomeAreaHint;
use App\Services\PostHogClient;
use App\Services\PostHogConsentChecker;
use App\Support\Country;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportEvents\SupportEvents;
use Livewire\Livewire;
use Tests\Helpers\TestablePostHogClient;
use Tests\Traits\CapturesLogRecords;

uses(CapturesLogRecords::class);

//
// AreaPicker (M086/S04-T01): the one component that sets a member's home area.
// Everything a user must see or click is asserted on the rendered HTML, never
// on a state flag (KNOWLEDGE L417). Wording is pinned through __(), never as
// a literal (K004).
//
// Geohashes are pinned literals (Geohash::tilePrefix at authoring time):
//   Berlin centroid 52.5173885/13.3951309 -> tile u33d, cell u33db
//   cell u33d9 centre 52.4926758/13.4252930 (Kreuzberg); quantised for the
//   geocoder: city 52.49/13.43 (two decimals), district 52.493/13.425 (three)
//   cell u281z is Munich's
//
// One Http::fake callback per test: callbacks stack, a second one never
// replaces the first (KNOWLEDGE L417). Hub-fixture serialization: see
// serializeCityRegistryWrites() in tests/Pest.php.
beforeEach(function () {
    serializeCityRegistryWrites();
    Cache::flush();
    Queue::fake();
    $this->captureLogRecords();
});

/** Berlin as the registry holds it (D359): OSM relation 62422 with its centroid. */
function areaPickerBerlin(): City
{
    return createHubCity('Berlin', 52.5173885, 13.3951309, [
        'osm_type' => 'R',
        'osm_id' => 62422,
        'osm_class' => 'boundary',
        'wikidata_id' => 'Q64',
    ]);
}

/** Munich as the registry holds it: OSM relation 62578. */
function areaPickerMunich(): City
{
    return createHubCity('Munich', 48.1375, 11.575, [
        'osm_type' => 'R',
        'osm_id' => 62578,
        'osm_class' => 'boundary',
        'wikidata_id' => 'Q1726',
    ]);
}

/** A member with no area (and no captured timezone) unless a test says otherwise. */
function areaPickerMember(?City $hub = null, ?string $cell = null): User
{
    $factory = User::factory();

    if ($hub !== null) {
        $factory = $factory->withHomeArea($hub, $cell);
    }

    return $factory->create();
}

/** A Nominatim /reverse body for a city-level object at zoom=10. */
function areaPickerCityBody(string $name, int $osmId, string $wikidata, string $lat, string $lon): array
{
    return [
        'osm_type' => 'relation',
        'osm_id' => $osmId,
        'lat' => $lat,
        'lon' => $lon,
        'name' => $name,
        'display_name' => $name.', Deutschland',
        'address' => ['city' => $name, 'country_code' => 'de'],
        'addresstype' => 'city',
        'category' => 'boundary',
        'type' => 'administrative',
        'extratags' => ['wikidata' => $wikidata],
    ];
}

/** A Nominatim /reverse body for a borough at zoom=13. */
function areaPickerDistrictBody(string $name): array
{
    return [
        'osm_type' => 'relation',
        'osm_id' => 55764,
        'lat' => '52.493',
        'lon' => '13.425',
        'name' => $name,
        'display_name' => $name.', Berlin',
        'addresstype' => 'borough',
        'category' => 'boundary',
        'type' => 'administrative',
    ];
}

/** A Nominatim /search result: a city the registry does not list yet. */
function areaPickerCityResult(string $name, int $osmId, string $lat, string $lon): array
{
    return [
        'osm_type' => 'relation',
        'osm_id' => $osmId,
        'lat' => $lat,
        'lon' => $lon,
        'name' => $name,
        'display_name' => $name.', Deutschland',
        'address' => ['city' => $name, 'country_code' => 'de'],
        'addresstype' => 'city',
        'category' => 'boundary',
        'type' => 'administrative',
        'extratags' => ['wikidata' => 'Q'.$osmId],
    ];
}

/** A Nominatim /search result: a district-scale place. */
function areaPickerPlaceResult(string $name, string $lat, string $lon, string $displayCity = 'Berlin'): array
{
    return [
        'osm_type' => 'relation',
        'osm_id' => 55764,
        'lat' => $lat,
        'lon' => $lon,
        'name' => $name,
        'display_name' => $name.', '.$displayCity.', Deutschland',
        'address' => ['suburb' => $name, 'city' => $displayCity, 'country_code' => 'de'],
        'addresstype' => 'suburb',
        'category' => 'boundary',
        'type' => 'administrative',
        'extratags' => [],
    ];
}

/** The key GeocodingService derives for a point at two decimals. */
function areaPickerPointKey(array $centre): string
{
    return number_format(round($centre['lat'], 2), 2, '.', '').','.number_format(round($centre['lng'], 2), 2, '.', '');
}

/**
 * Answer every Nominatim call a test allows — the city of a cell (zoom=10,
 * by quantised centre), its district (zoom=13) and /search — and throw on
 * anything else, so an unexpected request fails the test. ONE callback.
 *
 * @param  array<string, array<string, mixed>>  $cities  'lat,lon' => /reverse body
 * @param  array<string, mixed>|null  $district  the zoom=13 body; null = no district found
 * @param  list<array<string, mixed>>|null  $search  the /search results; null = no search is allowed
 */
function areaPickerFakeNominatim(array $cities = [], ?array $district = null, ?array $search = null): void
{
    // No return type: Http::response() answers with a promise.
    Http::fake(function (HttpRequest $request) use ($cities, $district, $search) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        if (str_ends_with($path, '/reverse')) {
            return match ($query['zoom'] ?? null) {
                '10' => Http::response($cities[($query['lat'] ?? '').','.($query['lon'] ?? '')] ?? ['error' => 'Unable to geocode'], 200),
                '13' => Http::response($district ?? ['error' => 'Unable to geocode'], 200),
                default => throw new RuntimeException('Unexpected zoom in the area picker: '.$request->uri()),
            };
        }

        if (str_ends_with($path, '/search')) {
            if ($search === null) {
                throw new RuntimeException('Unexpected search in the area picker: '.$request->uri());
            }

            return Http::response($search, 200);
        }

        throw new RuntimeException('Unexpected request in the area picker: '.$request->method().' '.$request->uri());
    });
}

/** Fail the test on any request at all: the code under test must stay offline. */
function areaPickerRefuseEveryRequest(): void
{
    Http::fake(function (HttpRequest $request): never {
        throw new RuntimeException('The area picker made a request: '.$request->method().' '.$request->uri());
    });
}

/**
 * The query of every request sent so far, in order.
 *
 * @return list<array<string, string>>
 */
function areaPickerSentRequests(): array
{
    return Http::recorded()
        ->map(function (array $pair): array {
            parse_str((string) parse_url($pair[0]->url(), PHP_URL_QUERY), $query);

            return $query;
        })
        ->values()
        ->all();
}

/**
 * A member's home columns exactly as the row holds them — raw values, no cast.
 *
 * @return array<string, string|null>
 */
function areaPickerStored(User $member): array
{
    $columns = ['home_city_id', 'home_precision', 'home_latitude', 'home_longitude', 'home_geohash_4', 'home_geohash_5', 'home_district', 'home_source'];

    $row = $member->fresh() ?? throw new RuntimeException('The member row is gone.');

    return Arr::only($row->getAttributes(), $columns) + array_fill_keys($columns, null);
}

/**
 * The browser events the component registers — the whole surface it accepts.
 *
 * @return array<string, string>
 */
function areaPickerListeners(): array
{
    return SupportEvents::getComponentListeners(Livewire::actingAs(areaPickerMember())->test(AreaPicker::class)->instance());
}

/**
 * The hub names of the ranked list, in the order the screen renders them.
 *
 * @return list<string>
 */
function areaPickerHubOrder($component): array
{
    preg_match_all('/wire:click="chooseHub\(\'([0-9a-f-]{36})\'\)"/', $component->html(), $matches);

    $names = City::query()->whereKey($matches[1])->pluck('city', 'id');

    return array_map(fn (string $id): string => (string) $names->get($id), $matches[1]);
}

/** The HTML of the registry combobox's listbox alone. */
function areaPickerListboxHtml($component): string
{
    preg_match('/<div id="area-registry-listbox".*?<\/div>/s', $component->html(), $match);

    return $match[0] ?? throw new RuntimeException('The registry listbox is not rendered.');
}

/** The JavaScript a response asked the browser to run, as one string. */
function areaPickerEmittedJs($component): string
{
    return json_encode($component->effects['xjs'] ?? [], JSON_THROW_ON_ERROR);
}

/** Bind a consent checker that grants analytics consent (the PostHogAnalyticsTest pattern). */
function areaPickerGrantAnalyticsConsent(): void
{
    $checker = test()->mock(PostHogConsentChecker::class);
    $checker->shouldReceive('hasAnalyticsConsent')->andReturn(true);
    app()->instance(PostHogConsentChecker::class, $checker);
}

// ═══════════════════════════════════════════════════════════
// THE SUGGESTION
// ═══════════════════════════════════════════════════════════

describe('the suggestion', function () {
    it('asks the browser for a cached device cell on mount, and nothing finer', function () {
        $component = Livewire::actingAs(areaPickerMember())->test(AreaPicker::class);

        $js = areaPickerEmittedJs($component);

        expect($js)->toContain('getGuestCell')
            ->toContain("CustomEvent('guest-cell-updated'")
            ->not->toContain('getGuestLocation')
            ->not->toContain('lat')
            ->not->toContain('lng');
    });

    it('shows the suggestion card and its Yes button when a device cell resolves', function () {
        $berlin = areaPickerBerlin();
        $member = areaPickerMember();
        areaPickerFakeNominatim(cities: ['52.49,13.43' => areaPickerCityBody('Berlin', 62422, 'Q64', '52.5173885', '13.3951309')]);

        $component = Livewire::actingAs($member)->test(AreaPicker::class)
            ->assertSeeHtml('data-area-state="list"')
            ->dispatch('guest-cell-updated', cell: 'u33d9', source: 'browser')
            ->assertSeeHtml('data-area-state="suggestion"')
            ->assertSee(__('location.content_we_think_you_re_in_city_area', ['city' => 'Berlin'], 'en'))
            ->assertSeeHtml(__('location.action_yes_area', ['area' => __('location.content_area_hub', ['city' => 'Berlin'], 'en')], 'en'))
            ->assertSeeHtml('wire:click="chooseDifferentArea"')
            ->assertDontSeeHtml('data-area-state="list"');

        // One lookup: the cell's centre at two decimals — never anything finer.
        expect(areaPickerSentRequests())->toBe([
            ['lat' => '52.49', 'lon' => '13.43', 'zoom' => '10', 'format' => 'jsonv2', 'addressdetails' => '1', 'extratags' => '1', 'namedetails' => '1'],
        ]);
        expect(CityCell::query()->find('u33d9')?->city_id)->toBe($berlin->id)
            ->and($component->instance()->hintSource)->toBe(HomeAreaHint::SOURCE_DEVICE_CELL)
            ->and($member->fresh()->hasHomeArea())->toBeFalse();

        // One tap: hub precision, source declared (the member picked the hub), the event the page listens for.
        $component->call('confirm')
            ->assertDispatched('area-set', precision: 'hub', source: 'declared', hintSource: 'device_cell')
            ->assertSeeHtml('data-area-state="confirmed"')
            ->assertSeeHtml(__('location.content_area_hub', ['city' => 'Berlin'], 'en'));

        expect(areaPickerStored($member))->toBe([
            'home_city_id' => $berlin->id,
            'home_precision' => 'hub',
            'home_latitude' => '52.5173885',
            'home_longitude' => '13.3951309',
            'home_geohash_4' => 'u33d',
            'home_geohash_5' => 'u33db',
            'home_district' => null,
            'home_source' => 'declared',
        ]);
    });

    it('pins the suggested hub\'s neighborhood straight from the suggestion: the device cell that suggested it refines it at once', function () {
        $berlin = areaPickerBerlin();
        $member = areaPickerMember();
        areaPickerFakeNominatim(
            cities: ['52.49,13.43' => areaPickerCityBody('Berlin', 62422, 'Q64', '52.5173885', '13.3951309')],
            district: areaPickerDistrictBody('Mitte'),
        );

        $component = Livewire::actingAs($member)->test(AreaPicker::class)
            // No suggestion, nothing to refine.
            ->assertSeeHtml('data-area-state="list"')
            ->assertDontSeeHtml('wire:click="refineSuggestion"')
            ->dispatch('guest-cell-updated', cell: 'u33d9', source: 'browser')
            ->assertSeeHtml('data-area-state="suggestion"')
            // The way to a neighborhood, named as one — no detour through "Choose a different area".
            ->assertSeeHtml('wire:click="refineSuggestion"')
            ->assertSee(__('location.heading_pin_your_neighborhood', [], 'en'))
            ->call('refineSuggestion')
            ->assertSet('cityId', $berlin->id)
            ->assertSeeHtml('data-area-state="refinement"')
            ->assertSet('pendingCell', 'u33d9')
            ->assertSeeHtml(__('location.action_yes_area', ['area' => __('location.content_area_neighborhood', ['city' => 'Berlin', 'district' => 'Mitte'], 'en')], 'en'));

        // The one tap on the suggestion stays the hub-only path: nothing is written before the member confirms the neighborhood.
        expect($member->fresh()->hasHomeArea())->toBeFalse()
            ->and(areaPickerSentRequests())->toHaveCount(2);

        $component->call('confirm')
            ->assertDispatched('area-set', precision: 'neighborhood', source: 'browser', hintSource: 'device_cell')
            ->assertSeeHtml('data-area-state="confirmed"');

        expect(areaPickerStored($member)['home_precision'])->toBe('neighborhood')
            ->and(areaPickerStored($member)['home_district'])->toBe('Mitte')
            ->and(areaPickerStored($member)['home_source'])->toBe('browser');
    });

    it('shows the hub list, not a suggestion, without a device cell — a typed browse city never is one', function () {
        $berlin = areaPickerBerlin();
        $hamburg = createHubCity('Hamburg', 53.551, 9.9937);
        areaPickerRefuseEveryRequest();

        Livewire::actingAs(areaPickerMember())->test(AreaPicker::class)
            ->assertSeeHtml('data-area-state="list"')
            ->assertDontSeeHtml('data-area-state="suggestion"')
            ->assertSeeHtml('wire:click="chooseHub(\''.$berlin->id.'\')"')
            ->assertSeeHtml('wire:click="chooseHub(\''.$hamburg->id.'\')"')
            ->assertSee($hamburg->city)
            ->assertSee(Country::label('DEU', app()->getLocale()));

        // The only browser events the component accepts are the cell bridge and its failure note: nothing hands it a coordinate.
        expect(areaPickerListeners())->toBe([
            'guest-cell-updated' => 'handleGuestCell',
            'guest-cell-failed' => 'deviceLocationFailed',
        ])
            ->and(Arr::only(
                (new ReflectionClass(AreaPicker::class))->getDefaultProperties(),
                ['lat', 'lng', 'guestLat', 'guestLng', 'latitude', 'longitude'],
            ))->toBe([]);
        Http::assertNothingSent();
    });

    it('re-runs the hint when a cell arrives, taking the screen back from the list', function () {
        areaPickerBerlin();
        areaPickerFakeNominatim(cities: ['52.49,13.43' => areaPickerCityBody('Berlin', 62422, 'Q64', '52.5173885', '13.3951309')]);

        Livewire::actingAs(areaPickerMember())->test(AreaPicker::class)
            ->call('chooseDifferentArea')
            ->assertSeeHtml('data-area-state="list"')
            ->dispatch('guest-cell-updated', cell: 'u33d9', source: 'browser')
            ->assertSeeHtml('data-area-state="suggestion"')
            ->assertDontSeeHtml('data-area-state="list"');
    });

    it('ignores a malformed cell without any lookup, and without spending the budget', function () {
        $berlin = areaPickerBerlin();
        CityCell::query()->create(['geohash' => 'u33d9', 'city_id' => $berlin->id]);
        areaPickerRefuseEveryRequest();

        $component = Livewire::actingAs(areaPickerMember())->test(AreaPicker::class);

        // The last one is six characters: a bare `$` in the pattern would still admit it.
        foreach (['u33d', 'u33d9x', 'U33D9', 'u33d-', 'azzzz', 'u33d ', '', "u33d9\n"] as $malformed) {
            $component->dispatch('guest-cell-updated', cell: $malformed, source: 'browser')
                ->assertDontSeeHtml('data-area-state="suggestion"');
        }

        Http::assertNothingSent();
        expect(CityCell::query()->count())->toBe(1);

        // The malformed cells spent nothing of the budget: ten good ones are still honoured.
        for ($i = 0; $i < 10; $i++) {
            $component->dispatch('guest-cell-updated', cell: 'u33d9', source: 'browser');
        }

        $component->assertSeeHtml('data-area-state="suggestion"');
        expect($this->logRecord('guest_location.rate_limited'))->toBeNull();
    });

    it('stops honouring updates once the limiter is exceeded', function () {
        $berlin = areaPickerBerlin();
        CityCell::query()->create(['geohash' => 'u33d9', 'city_id' => $berlin->id]);
        areaPickerRefuseEveryRequest();

        $component = Livewire::actingAs(areaPickerMember())->test(AreaPicker::class);

        for ($i = 0; $i < 10; $i++) {
            $component->dispatch('guest-cell-updated', cell: 'u33d9', source: 'browser');
        }

        $component->assertSeeHtml('data-area-state="suggestion"');

        // The eleventh is a cell that would need an upstream lookup: it is ignored, not resolved.
        $component->dispatch('guest-cell-updated', cell: 'u281z', source: 'browser')
            ->assertSee(__('location.content_we_think_you_re_in_city_area', ['city' => 'Berlin'], 'en'))
            ->assertDontSee(__('location.content_we_think_you_re_in_city_area', ['city' => 'Munich'], 'en'));

        Http::assertNothingSent();
        expect(CityCell::query()->count())->toBe(1);

        $limited = $this->logRecord('guest_location.rate_limited');
        expect($limited)->not->toBeNull();

        expect($limited['context'])->toBe(['ip_hash' => hash('sha256', '127.0.0.1'), 'source' => 'browser']);
    });

    it('does not re-hint a member who already holds an area', function () {
        $berlin = areaPickerBerlin();
        $member = areaPickerMember($berlin);
        areaPickerRefuseEveryRequest();

        Livewire::actingAs($member)->test(AreaPicker::class)
            ->dispatch('guest-cell-updated', cell: 'u33d9', source: 'browser')
            ->assertSeeHtml('data-area-state="confirmed"')
            ->assertDontSeeHtml('data-area-state="suggestion"');

        Http::assertNothingSent();
    });
});

// ═══════════════════════════════════════════════════════════
// CHOOSING FROM THE LIST
// ═══════════════════════════════════════════════════════════

describe('choosing from the list', function () {
    it('searches our own registry as a combobox and never the geocoder', function () {
        createHubCity('Hamburg', 53.551, 9.9937);
        createHubCity('München', 48.1375, 11.575);
        createHubCity('Berlin', 52.5173885, 13.3951309);
        areaPickerRefuseEveryRequest();

        // A typo: trigram similarity finds Hamburg.
        $component = Livewire::actingAs(areaPickerMember())->test(AreaPicker::class)
            ->set('search', 'Hamborg')
            ->call('searchRegistry')
            ->assertSeeHtml('role="combobox"')
            ->assertSeeHtml('aria-autocomplete="list"')
            ->assertSeeHtml('aria-expanded="true"')
            ->assertSeeHtml('aria-controls="area-registry-listbox"')
            ->assertSeeHtml('id="area-registry-listbox"')
            ->assertSeeHtml('role="listbox"')
            ->assertSeeHtml('role="option"')
            ->assertSeeHtml('aria-live="polite"')
            ->assertSee(trans_choice('location.content_registry_result_count', 1, [], 'en'));

        expect(areaPickerListboxHtml($component))->toContain('Hamburg')->not->toContain('Berlin');

        // The normalized exact match: "Muenchen" is München.
        $component->set('search', 'Muenchen')->call('searchRegistry');

        expect(areaPickerListboxHtml($component))->toContain('München');

        // Too short to search: the listbox is closed.
        $component->set('search', 'H')->call('searchRegistry')
            ->assertSeeHtml('aria-expanded="false"')
            ->assertDontSeeHtml('id="area-registry-listbox"');

        Http::assertNothingSent();
    });

    it('names the hubs of the list in the language of the reader, and finds a hub typed under its other name', function () {
        app()->setLocale('de');
        // The production shape: a row keyed on "Munich", with what OpenStreetMap
        // calls it in each language (D390).
        createHubCity('Munich', 48.1375, 11.575, [
            'slug' => 'munich',
            'display_name' => ['en' => 'Munich', 'de' => 'München'],
        ]);
        createHubCity('Berlin', 52.5173885, 13.3951309);
        areaPickerRefuseEveryRequest();

        // Four letters in, the list already offers the hub — named in German.
        $component = Livewire::actingAs(areaPickerMember())->test(AreaPicker::class)
            ->set('search', 'Münc')
            ->call('searchRegistry');

        expect(areaPickerListboxHtml($component))->toContain('München')->not->toContain('Munich');

        // The exact German name needs no similarity at all.
        $component->set('search', 'München')->call('searchRegistry');

        expect(areaPickerListboxHtml($component))->toContain('München');

        Http::assertNothingSent();
    });

    it('offers elsewhere candidates from ONE geocoder search, restricted to the hinted country', function () {
        areaPickerBerlin();
        areaPickerFakeNominatim(search: [
            areaPickerCityResult('Hamburg', 900001, '53.551', '9.9937'),
            areaPickerCityResult('Hambergen', 900002, '53.3', '9.2'),
        ]);

        $component = Livewire::withHeaders(['CF-IPCountry' => 'DE'])->actingAs(areaPickerMember())->test(AreaPicker::class)
            ->assertSet('hintSource', 'ip_country')
            ->set('search', 'Hamburg')
            ->call('searchRegistry')
            ->call('searchElsewhere')
            ->assertSeeHtml('data-area-state="list"')
            ->assertSee(__('location.content_elsewhere_results', [], 'en'))
            ->assertSee('Hamburg')
            ->assertSee('Hambergen')
            ->assertSee(Country::label('DEU', app()->getLocale()))
            ->assertSeeHtml('wire:click="chooseCandidate(0)"');

        // Exactly one request, narrowed to the country the hint gave (alpha-3 in, alpha-2 on the wire).
        Http::assertSentCount(1);
        expect(areaPickerSentRequests())->toBe([
            ['q' => 'Hamburg', 'limit' => '5', 'format' => 'jsonv2', 'addressdetails' => '1', 'extratags' => '1', 'namedetails' => '1', 'countrycodes' => 'de'],
        ]);

        // Picking one resolves it into the registry — and makes no second geocoder call.
        $component->call('chooseCandidate', 0)
            ->assertSeeHtml('data-area-state="refinement"')
            ->assertSee(__('location.content_area_hub', ['city' => 'Hamburg'], 'en'));

        Http::assertSentCount(1);

        $hamburg = City::query()->where('slug', 'hamburg')->first();
        expect($hamburg)->not->toBeNull();
        expect($hamburg->osm_id)->toBe(900001)
            ->and($hamburg->country)->toBe('DEU');
    });

    it('says so when the elsewhere search finds no city, and refuses a too-short search', function () {
        // A station is not a city: GeocodingService filters it out, so the search comes back empty.
        $station = array_replace(areaPickerCityResult('Hamburg Hauptbahnhof', 900003, '53.552', '10.006'), [
            'addresstype' => 'train_station',
            'category' => 'railway',
        ]);
        areaPickerFakeNominatim(search: [$station]);

        // Too short: refused before any request.
        Livewire::actingAs(areaPickerMember())->test(AreaPicker::class)
            ->call('searchElsewhere')
            ->assertSee(__('location.error_area_search_too_short', [], 'en'));

        Http::assertNothingSent();

        Livewire::actingAs(areaPickerMember())->test(AreaPicker::class)
            ->set('search', 'Hamburg')
            ->call('searchRegistry')
            ->call('searchElsewhere')
            ->assertSee(__('location.content_no_elsewhere_results', [], 'en'))
            ->assertDontSeeHtml('wire:click="chooseCandidate(')
            ->assertSeeHtml('data-area-state="list"');

        Http::assertSentCount(1);
    });

    it('sends the geocoder at most 200 characters of a search', function (int $length, int $requests) {
        // No city name comes near the limit: a longer text is a tampered request,
        // and nothing upstream runs for it. At the limit the text is searched as typed.
        areaPickerFakeNominatim(search: [areaPickerCityResult('Hamburg', 900003, '53.552', '10.006')]);

        Livewire::actingAs(areaPickerMember())->test(AreaPicker::class)
            ->set('search', str_repeat('x', $length))
            ->call('searchRegistry')
            ->call('searchElsewhere');

        expect(Http::recorded()->count())->toBe($requests);
    })->with([
        '200 characters are searched' => [200, 1],
        '201 characters are refused without a request' => [201, 0],
    ]);

    it('runs the registry search for at most 200 characters', function (int $length, bool $searched) {
        // The trigram search runs on every render of the list; it is the
        // index-heavy leg, and an over-long text never reaches it.
        DB::enableQueryLog();

        Livewire::actingAs(areaPickerMember())->test(AreaPicker::class)
            ->set('search', str_repeat('x', $length))
            ->call('searchRegistry');

        $trigramRan = collect(DB::getQueryLog())
            ->pluck('query')
            ->contains(fn (string $sql): bool => str_contains($sql, 'similarity('));

        expect($trigramRan)->toBe($searched);
    })->with([
        '200 characters are searched' => [200, true],
        '201 characters are not' => [201, false],
    ]);

    it('ignores a hub it does not show', function () {
        $hidden = createHubCity('Hidden City', 1.0, 1.0, ['hidden' => true]);
        areaPickerRefuseEveryRequest();

        Livewire::actingAs(areaPickerMember())->test(AreaPicker::class)
            ->call('chooseHub', $hidden->id)
            ->call('chooseHub', '00000000-0000-0000-0000-000000000000')
            ->assertDontSeeHtml('data-area-state="refinement"');
    });
});

// ═══════════════════════════════════════════════════════════
// REFINING TO A NEIGHBORHOOD
// ═══════════════════════════════════════════════════════════

describe('refining to a neighborhood', function () {
    it('gives a neighborhood after confirming a device cell inside the chosen hub', function () {
        $berlin = areaPickerBerlin();
        $member = areaPickerMember();
        areaPickerFakeNominatim(
            cities: ['52.49,13.43' => areaPickerCityBody('Berlin', 62422, 'Q64', '52.5173885', '13.3951309')],
            district: areaPickerDistrictBody('Mitte'),
        );

        $component = Livewire::actingAs($member)->test(AreaPicker::class)
            ->call('chooseHub', $berlin->id)
            ->assertSeeHtml('data-area-state="refinement"')
            ->assertSee(__('location.heading_pin_your_neighborhood', [], 'en'))
            ->assertSeeHtml('wire:click="useDeviceLocation"')
            ->assertSeeHtml('wire:submit="searchDistrict"')
            ->dispatch('guest-cell-updated', cell: 'u33d9', source: 'browser')
            ->assertSee(__('location.content_device_neighborhood_found', ['city' => 'Berlin'], 'en'))
            ->assertSeeHtml(__('location.action_yes_area', ['area' => __('location.content_area_neighborhood', ['city' => 'Berlin', 'district' => 'Mitte'], 'en')], 'en'))
            ->assertDontSee(__('location.error_could_not_detect_neighborhood', [], 'en'));

        // Nothing is written before the member confirms.
        expect($member->fresh()->hasHomeArea())->toBeFalse();

        $component->call('confirm')
            ->assertDispatched('area-set', precision: 'neighborhood', source: 'browser', hintSource: null)
            ->assertSeeHtml('data-area-state="confirmed"')
            ->assertSeeHtml(__('location.content_area_neighborhood', ['city' => 'Berlin', 'district' => 'Mitte'], 'en'));

        expect(areaPickerStored($member))->toBe([
            'home_city_id' => $berlin->id,
            'home_precision' => 'neighborhood',
            'home_latitude' => '52.4926758',
            'home_longitude' => '13.4252930',
            'home_geohash_4' => 'u33d',
            'home_geohash_5' => 'u33d9',
            'home_district' => 'Mitte',
            'home_source' => 'browser',
        ]);

        // The cell's city and its district — both for the cell centre, both cached for the confirm.
        Http::assertSentCount(2);
        expect(areaPickerSentRequests()[1])->toBe(['lat' => '52.493', 'lon' => '13.425', 'zoom' => '13', 'format' => 'jsonv2']);
    });

    it('makes no request for the district field until it is submitted', function () {
        $berlin = areaPickerBerlin();
        $member = areaPickerMember();
        areaPickerFakeNominatim(
            cities: ['52.49,13.43' => areaPickerCityBody('Berlin', 62422, 'Q64', '52.5173885', '13.3951309')],
            district: areaPickerDistrictBody('Friedrichshain-Kreuzberg'),
            search: [areaPickerPlaceResult('Kreuzberg', '52.4926758', '13.4252930')],
        );

        $component = Livewire::actingAs($member)->test(AreaPicker::class)
            ->call('chooseHub', $berlin->id)
            ->set('district', 'Kreuzberg');

        // Typing costs nothing: the field is not live.
        Http::assertNothingSent();
        $component->assertDontSeeHtml('id="area-district-option-0"');

        $component->call('searchDistrict')
            ->assertSeeHtml('wire:click="chooseDistrict(0)"');

        // One request, bounded to a 25 km box around the hub's centroid.
        Http::assertSentCount(1);
        $request = areaPickerSentRequests()[0];
        expect(Arr::except($request, ['viewbox']))->toBe([
            'q' => 'Kreuzberg', 'limit' => '5', 'format' => 'jsonv2', 'addressdetails' => '1', 'extratags' => '1', 'namedetails' => '1', 'bounded' => '1',
        ]);
        [$minLng, $minLat, $maxLng, $maxLat] = array_map('floatval', explode(',', $request['viewbox']));
        expect(round($minLat, 3))->toBe(52.293)
            ->and(round($maxLat, 3))->toBe(52.742)
            ->and(round($minLng, 3))->toBe(13.026)
            ->and(round($maxLng, 3))->toBe(13.764);

        $component->call('chooseDistrict', 0)
            ->assertDispatched('area-set', precision: 'neighborhood', source: 'declared')
            ->assertSeeHtml('data-area-state="confirmed"');

        // The stored and shown district is the one derived from the cell centre — never the typed text.
        expect(areaPickerStored($member))->toBe([
            'home_city_id' => $berlin->id,
            'home_precision' => 'neighborhood',
            'home_latitude' => '52.4926758',
            'home_longitude' => '13.4252930',
            'home_geohash_4' => 'u33d',
            'home_geohash_5' => 'u33d9',
            'home_district' => 'Friedrichshain-Kreuzberg',
            'home_source' => 'declared',
        ]);
        $component->assertSeeHtml(__('location.content_area_neighborhood', ['city' => 'Berlin', 'district' => 'Friedrichshain-Kreuzberg'], 'en'))
            ->assertDontSeeHtml(__('location.content_area_neighborhood', ['city' => 'Berlin', 'district' => 'Kreuzberg'], 'en'));

        // The search, then the cell's city and its district.
        Http::assertSentCount(3);
    });

    it('refuses a district search shorter than two characters, without a request', function () {
        $berlin = areaPickerBerlin();
        areaPickerRefuseEveryRequest();

        Livewire::actingAs(areaPickerMember())->test(AreaPicker::class)
            ->call('chooseHub', $berlin->id)
            ->set('district', 'K')
            ->call('searchDistrict')
            ->assertSee(__('location.error_area_search_too_short', [], 'en'));

        Http::assertNothingSent();
    });

    it('sends the geocoder at most 200 characters of a district search', function (int $length, int $requests) {
        $berlin = areaPickerBerlin();
        areaPickerFakeNominatim(search: [areaPickerCityResult('Mitte', 900003, '52.523', '13.401')]);

        Livewire::actingAs(areaPickerMember())->test(AreaPicker::class)
            ->call('chooseHub', $berlin->id)
            ->set('district', str_repeat('x', $length))
            ->call('searchDistrict');

        expect(Http::recorded()->count())->toBe($requests);
    })->with([
        '200 characters are searched' => [200, 1],
        '201 characters are refused without a request' => [201, 0],
    ]);

    it('refuses a device cell outside the chosen hub with the message and keeps hub precision', function () {
        $berlin = areaPickerBerlin();
        areaPickerMunich();
        $member = areaPickerMember($berlin);
        $before = areaPickerStored($member);
        areaPickerFakeNominatim(cities: [
            areaPickerPointKey(Geohash::cellCentre('u281z')) => areaPickerCityBody('Munich', 62578, 'Q1726', '48.1375000', '11.5750000'),
        ]);

        Livewire::actingAs($member)->test(AreaPicker::class)
            ->assertSeeHtml('data-area-state="confirmed"')
            ->call('change')
            ->assertDontSeeHtml('data-area-state="confirmed"')
            ->call('chooseHub', $berlin->id)
            ->dispatch('guest-cell-updated', cell: 'u281z', source: 'browser')
            ->assertSee(__('location.error_could_not_detect_neighborhood', [], 'en'))
            ->assertSeeHtml(__('location.action_yes_area', ['area' => __('location.content_area_hub', ['city' => 'Berlin'], 'en')], 'en'))
            ->assertDontSee(__('location.content_device_neighborhood_found', [], 'en'));

        // One lookup — the cell's city; its district was never asked for. Nothing was written.
        Http::assertSentCount(1);
        expect(areaPickerStored($member))->toBe($before)
            ->and($this->logRecord('home_area.set'))->toBeNull();

        expect($this->logRecord('area_picker.neighborhood_refused')['context'])->toBe(['reason' => 'other_city']);
    });

    it('refuses a district result whose cell lies outside the chosen hub, and writes nothing', function () {
        $berlin = areaPickerBerlin();
        $member = areaPickerMember($berlin);
        $before = areaPickerStored($member);
        areaPickerFakeNominatim(
            cities: [areaPickerPointKey(Geohash::cellCentre('u281z')) => areaPickerCityBody('Munich', 62578, 'Q1726', '48.1375000', '11.5750000')],
            search: [areaPickerPlaceResult('Au am Leithaberge', '48.1375', '11.575', 'München')],
        );

        Livewire::actingAs($member)->test(AreaPicker::class, ['mode' => 'profile'])
            ->call('change')
            ->call('chooseHub', $berlin->id)
            ->set('district', 'Au')
            ->call('searchDistrict')
            ->call('chooseDistrict', 0)
            ->assertSee(__('location.error_could_not_detect_neighborhood', [], 'en'))
            ->assertDontSeeHtml('data-area-state="confirmed"')
            ->assertNotDispatched('area-set');

        expect(areaPickerStored($member))->toBe($before)
            ->and($this->logRecord('home_area.set'))->toBeNull();
    });

    it('keeps the list and the hub on a denied device permission', function () {
        $berlin = areaPickerBerlin();
        $member = areaPickerMember();
        areaPickerRefuseEveryRequest();

        $component = Livewire::actingAs($member)->test(AreaPicker::class)
            ->call('chooseHub', $berlin->id)
            ->assertSeeHtml('data-area-state="refinement"');

        // The button asks the browser for a cell — never a coordinate — and reports a missing fix
        // through a browser event, the same route the cell itself takes.
        $component->call('useDeviceLocation');
        $js = areaPickerEmittedJs($component);
        expect($js)->toContain('requestBrowserCell')
            ->toContain("'guest-cell-updated'")
            ->toContain("'guest-cell-failed'")
            ->not->toContain('requestBrowserLocation')
            ->not->toContain('lat')
            ->not->toContain('lng');

        // The browser found nothing (permission denied, unavailable or unsupported).
        $component->dispatch('guest-cell-failed')
            ->assertSee(__('location.error_could_not_detect_neighborhood', [], 'en'))
            ->assertSeeHtml('data-area-state="list"')
            ->assertSeeHtml('data-area-state="refinement"')
            ->assertSeeHtml('wire:click="chooseHub(\''.$berlin->id.'\')"')
            ->assertSeeHtml(__('location.action_yes_area', ['area' => __('location.content_area_hub', ['city' => 'Berlin'], 'en')], 'en'));

        // Confirming keeps hub precision.
        $component->call('confirm');

        $stored = areaPickerStored($member);
        expect($stored['home_precision'])->toBe('hub')
            ->and($stored['home_geohash_5'])->toBe('u33db');
        Http::assertNothingSent();
    });

    it('offers no district search around a hub that carries no centroid', function () {
        $legacy = City::factory()->create([
            'slug' => 'legacy-hub', 'city' => 'Legacy Hub', 'latitude' => null, 'longitude' => null,
            'featured' => true, 'curation_state' => 'curated',
        ]);
        areaPickerRefuseEveryRequest();

        Livewire::actingAs(areaPickerMember())->test(AreaPicker::class)
            ->call('chooseHub', $legacy->id)
            ->set('district', 'Mitte')
            ->call('searchDistrict')
            ->assertSee(__('location.error_neighborhood_search_unavailable', [], 'en'));

        Http::assertNothingSent();
    });
});

// ═══════════════════════════════════════════════════════════
// SKIP, CHANGE, REMOVE
// ═══════════════════════════════════════════════════════════

describe('skip, change and remove', function () {
    it('always offers Skip while onboarding, and dispatches area-skipped with the hint', function () {
        $berlin = areaPickerBerlin();
        $member = areaPickerMember($berlin);
        areaPickerRefuseEveryRequest();

        // Visible with an area on record...
        Livewire::actingAs($member)->test(AreaPicker::class)
            ->assertSeeHtml('data-area-state="confirmed"')
            ->assertSeeHtml('wire:click="skip"')
            ->call('skip')
            ->assertDispatched('area-skipped', hintSource: null);

        // ...and while choosing.
        Livewire::actingAs(areaPickerMember())->test(AreaPicker::class)
            ->assertSeeHtml('data-area-state="list"')
            ->assertSeeHtml('wire:click="skip"');

        // Skipping writes nothing.
        expect(areaPickerStored($member)['home_city_id'])->toBe($berlin->id);
    });

    it('offers Change in every mode and Remove outside onboarding', function () {
        $berlin = areaPickerBerlin();
        $member = areaPickerMember($berlin);
        areaPickerRefuseEveryRequest();

        Livewire::actingAs($member)->test(AreaPicker::class, ['mode' => 'onboarding'])
            ->assertSeeHtml('data-area-state="confirmed"')
            ->assertSeeHtml('wire:click="change"')
            ->assertDontSeeHtml('wire:click="remove"')
            ->assertSeeHtml('wire:click="skip"');

        Livewire::actingAs($member)->test(AreaPicker::class, ['mode' => 'profile'])
            ->assertSeeHtml('wire:click="change"')
            ->assertSeeHtml('wire:click="remove"')
            ->assertDontSeeHtml('wire:click="skip"')
            ->assertDontSee(__('location.heading_where_do_you_play', [], 'en'));

        Livewire::actingAs($member)->test(AreaPicker::class, ['mode' => 'prompt'])
            ->assertSeeHtml('wire:click="change"')
            ->assertSeeHtml('wire:click="remove"')
            ->assertSee(__('location.heading_where_do_you_play', [], 'en'))
            ->assertDontSeeHtml('wire:click="skip"');
    });

    it('dispatches area-cleared on remove and clears every home column', function () {
        $berlin = areaPickerBerlin();
        $member = areaPickerMember($berlin, 'u33d9');
        areaPickerRefuseEveryRequest();

        Livewire::actingAs($member)->test(AreaPicker::class, ['mode' => 'profile'])
            ->call('remove')
            ->assertDispatched('area-cleared')
            ->assertSeeHtml('data-area-state="list"');

        expect(areaPickerStored($member))->toBe(array_fill_keys(array_keys(areaPickerStored($member)), null))
            ->and($member->fresh()->hasHomeArea())->toBeFalse();
    });

    it('leaves the stored area in place on Change until a new one is confirmed', function () {
        $berlin = areaPickerBerlin();
        $hamburg = createHubCity('Hamburg', 53.551, 9.9937);
        $member = areaPickerMember($berlin);
        areaPickerRefuseEveryRequest();

        Livewire::actingAs($member)->test(AreaPicker::class, ['mode' => 'profile'])
            ->call('change')
            ->assertSeeHtml('data-area-state="list"')
            ->call('chooseHub', $hamburg->id)
            ->assertSee(__('location.content_area_hub', ['city' => 'Hamburg'], 'en'))
            ->assertDontSeeHtml('data-area-state="confirmed"');

        expect(areaPickerStored($member)['home_city_id'])->toBe($berlin->id);

        Livewire::actingAs($member)->test(AreaPicker::class, ['mode' => 'profile'])
            ->call('change')
            ->call('chooseHub', $hamburg->id)
            ->call('confirm');

        expect(areaPickerStored($member)['home_city_id'])->toBe($hamburg->id);
    });

    it('writes nothing when there is nothing to confirm', function () {
        $member = areaPickerMember();
        areaPickerRefuseEveryRequest();

        Livewire::actingAs($member)->test(AreaPicker::class)
            ->call('confirm')
            ->assertNotDispatched('area-set');

        expect($member->fresh()->hasHomeArea())->toBeFalse();
    });
});

// ═══════════════════════════════════════════════════════════
// THE HINT
// ═══════════════════════════════════════════════════════════

describe('the hint', function () {
    it('ranks featured first, then members, then the hinted country, then by name', function () {
        createHubCity('Vienna', 48.208, 16.373, ['country' => 'AUT', 'members_count' => 5]);
        createHubCity('Hamburg', 53.551, 9.9937, ['members_count' => 5]);
        createHubCity('Berlin', 52.5173885, 13.3951309, ['members_count' => 5]);
        createHubCity('Leipzig', 51.34, 12.37, ['members_count' => null]);
        createHubCity('Munich', 48.1375, 11.575, ['featured' => true, 'curation_state' => 'curated', 'members_count' => 1]);
        areaPickerRefuseEveryRequest();

        $component = Livewire::withHeaders(['CF-IPCountry' => 'DE'])->actingAs(areaPickerMember())->test(AreaPicker::class);

        expect(areaPickerHubOrder($component))->toBe(['Munich', 'Berlin', 'Hamburg', 'Vienna', 'Leipzig'])
            ->and($component->instance()->hintSource)->toBe('ip_country')
            ->and($component->instance()->countryCodes)->toBe(['DEU']);
    });

    it('falls back to the timezone, then to nothing', function () {
        createHubCity('Vienna', 48.208, 16.373, ['country' => 'AUT', 'members_count' => 5]);
        createHubCity('Berlin', 52.5173885, 13.3951309, ['members_count' => 5]);
        areaPickerRefuseEveryRequest();

        $byTimezone = Livewire::actingAs(User::factory()->create(['timezone' => 'Europe/Berlin']))->test(AreaPicker::class);

        expect($byTimezone->instance()->hintSource)->toBe('timezone')
            ->and($byTimezone->instance()->countryCodes)->toBe(['DEU'])
            ->and(areaPickerHubOrder($byTimezone))->toBe(['Berlin', 'Vienna']);

        $nothing = Livewire::actingAs(User::factory()->create(['timezone' => 'UTC']))->test(AreaPicker::class);

        expect($nothing->instance()->hintSource)->toBeNull()
            ->and($nothing->instance()->countryCodes)->toBe([])
            ->and(areaPickerHubOrder($nothing))->toBe(['Berlin', 'Vienna']);

        // Cloudflare's code for a Tor exit is no country.
        $unknown = Livewire::withHeaders(['CF-IPCountry' => 'T1'])->actingAs(areaPickerMember())->test(AreaPicker::class);

        expect($unknown->instance()->hintSource)->toBeNull()
            ->and($unknown->instance()->countryCode)->toBeNull();
    });

    it('offers at most eight hubs and no hidden one', function () {
        foreach (['Aalen', 'Bonn', 'Celle', 'Dresden', 'Emden', 'Flensburg', 'Gera', 'Halle', 'Iserlohn', 'Jena'] as $name) {
            createHubCity($name, 50.0, 10.0);
        }

        createHubCity('Hidden City', 1.0, 1.0, ['hidden' => true]);
        areaPickerRefuseEveryRequest();

        $component = Livewire::actingAs(areaPickerMember())->test(AreaPicker::class);

        expect(areaPickerHubOrder($component))->toHaveCount(8)->not->toContain('Hidden City');
    });
});

// ═══════════════════════════════════════════════════════════
// THE DASHBOARD RE-ASK (PROMPT MODE)
// ═══════════════════════════════════════════════════════════

describe('the dashboard re-ask', function () {
    it('captures dashboard_reask_shown once per session and dashboard_reask_confirmed on confirm', function () {
        Config::set('posthog.enabled', true);
        Config::set('posthog.api_key', 'phc_test_key');
        $client = new TestablePostHogClient;
        $this->app->instance(PostHogClient::class, $client);
        areaPickerGrantAnalyticsConsent();

        $berlin = areaPickerBerlin();
        $member = areaPickerMember();
        areaPickerRefuseEveryRequest();

        // Two mounts, one session: shown is captured once.
        Livewire::actingAs($member)->test(AreaPicker::class, ['mode' => 'prompt']);
        Livewire::actingAs($member)->test(AreaPicker::class, ['mode' => 'prompt'])
            ->call('chooseHub', $berlin->id)
            ->call('confirm');

        expect(array_column($client->capturedCalls, 'event'))->toBe([
            'onboarding.dashboard_reask_shown',
            'onboarding.dashboard_reask_confirmed',
        ])->and($client->capturedCalls[0]['properties'])->toBe(['hint_source' => null])
            ->and($client->capturedCalls[1]['properties'])->toBe(['precision' => 'hub', 'source' => 'declared'])
            ->and($client->capturedCalls[0]['distinctId'])->toBe($member->id);
    });

    it('captures nothing outside prompt mode', function () {
        Config::set('posthog.enabled', true);
        $client = new TestablePostHogClient;
        $this->app->instance(PostHogClient::class, $client);
        areaPickerGrantAnalyticsConsent();

        $berlin = areaPickerBerlin();
        $member = areaPickerMember();
        areaPickerRefuseEveryRequest();

        Livewire::actingAs($member)->test(AreaPicker::class)
            ->call('chooseHub', $berlin->id)
            ->call('confirm');

        expect($client->capturedCalls)->toHaveCount(0);
    });
});
