<?php

use App\Enums\VenueType;
use App\Livewire\Components\VenuePicker;
use App\Models\City;
use App\Models\Location;
use App\Models\User;
use App\Services\Geohash;
use App\Services\VenueIntakeService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

//
// VenuePicker v2 (M086/S05-T03): the picker chooses, the parent's save creates.
// A stored venue is emitted as its row id; a place that does not exist yet is
// emitted as a server-held candidate key. No locations row exists before the
// parent saves — every test that reaches a choice asserts the count.
//
// One Http::fake callback per test: callbacks stack, a second one never
// replaces the first (KNOWLEDGE L417). Anything a host must see or click is
// asserted on the rendered HTML, never on a state flag alone.

beforeEach(function () {
    Cache::flush();
    $this->user = User::factory()->create();
});

// ── Fixtures ──────────────────────────────────────────────

/**
 * The Nominatim /search body for one café: node 240109033, amenity/cafe,
 * Torstraße 1, Berlin.
 *
 * @return array<string, mixed>
 */
function pickerCafeResult(): array
{
    return [
        'osm_type' => 'node',
        'osm_id' => 240109033,
        'lat' => '52.5288',
        'lon' => '13.3994',
        'name' => 'Café Berlin',
        'display_name' => 'Café Berlin, Torstraße 1, Mitte, Berlin, Deutschland',
        'address' => [
            'road' => 'Torstraße',
            'house_number' => '1',
            'postcode' => '10119',
            'city' => 'Berlin',
            'country_code' => 'de',
        ],
        'addresstype' => 'amenity',
        'category' => 'amenity',
        'type' => 'cafe',
        'place_id' => 258812410,
        'extratags' => [
            'wikidata' => 'Q1234567',
        ],
    ];
}

/**
 * What GeocodingService::searchPlaces() makes of pickerCafeResult().
 *
 * @return array<string, mixed>
 */
function pickerCafeCandidate(): array
{
    return [
        'osm_type' => 'node',
        'osm_id' => 240109033,
        'osm_class' => 'amenity',
        'wikidata_id' => 'Q1234567',
        'name' => 'Café Berlin',
        'display_name' => 'Café Berlin, Torstraße 1, Mitte, Berlin, Deutschland',
        'latitude' => 52.5288,
        'longitude' => 13.3994,
        'address' => [
            'road' => 'Torstraße',
            'house_number' => '1',
            'postcode' => '10119',
            'city' => 'Berlin',
            'country_code' => 'DEU',
        ],
        'addresstype' => 'amenity',
        'country_code' => 'DEU',
        'place_id' => '258812410',
    ];
}

/**
 * $count Nominatim /search rows, each a distinct place in Berlin.
 *
 * @return list<array<string, mixed>>
 */
function pickerManyResults(int $count): array
{
    return array_map(static fn (int $i): array => [
        'osm_type' => 'node',
        'osm_id' => 240109000 + $i,
        'lat' => '52.5288',
        'lon' => '13.3994',
        'name' => 'Place '.$i,
        'display_name' => 'Place '.$i.', Torstraße, Berlin, Deutschland',
        'address' => [
            'road' => 'Torstraße',
            'house_number' => (string) $i,
            'postcode' => '10119',
            'city' => 'Berlin',
            'country_code' => 'de',
        ],
        'addresstype' => 'amenity',
        'category' => 'amenity',
        'type' => 'cafe',
        'place_id' => 258812400 + $i,
    ], range(0, $count - 1));
}

/**
 * Answer the one /search the picker makes, and refuse any other request.
 */
function pickerFakeSearch(array $body): void
{
    // No return type: Http::response() answers with a promise.
    Http::fake(function (HttpRequest $request) use ($body) {
        if (str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/search')) {
            return Http::response($body, 200);
        }

        throw new RuntimeException('Unexpected request while searching: '.$request->method().' '.$request->uri());
    });
}

/**
 * Fail the test on any request at all: the picker must stay offline.
 */
function pickerFakeNothing(): void
{
    Http::fake(function (HttpRequest $request) {
        throw new RuntimeException('The picker must stay offline (still requested: '.$request->method().' '.$request->uri.')');
    });
}

/**
 * The query string of a recorded request, as it was sent.
 *
 * @return array<string, string>
 */
function pickerSentQuery(int $index): array
{
    $recorded = Http::recorded();
    parse_str((string) parse_url($recorded[$index][0]->url(), PHP_URL_QUERY), $query);

    return $query;
}

function pickerAsHost(User $user): Testable
{
    return Livewire::actingAs($user)->test(VenuePicker::class);
}

// ── Venue search (the default mode) ───────────────────────

it('renders with no location set and shows venue CTA', function () {
    Livewire::test(VenuePicker::class)
        ->assertSet('locationId', null)
        ->assertSet('candidateKey', null)
        ->assertSet('locationConfirmed', false)
        ->assertSee(__('venues.action_choose_venue'));
});

it('renders with existing venue pre-selected', function () {
    $venue = Location::factory()->create([
        'is_verified' => true,
        'venue_type' => VenueType::Cafe,
        'name' => 'Test Cafe',
        'city' => 'Berlin',
    ]);

    Livewire::test(VenuePicker::class, ['locationId' => $venue->id])
        ->assertSet('locationId', $venue->id)
        ->assertSet('locationConfirmed', true)
        ->assertSee('Test Cafe');
});

it('emits the row id of a stored venue and creates nothing', function () {
    $venue = Location::factory()->create([
        'is_verified' => true,
        'venue_type' => VenueType::Cafe,
        'name' => 'Board Cafe',
        'city' => 'Berlin',
        'address' => 'Main St 1',
        'latitude' => 52.52,
        'longitude' => 13.41,
    ]);
    $count = Location::count();

    pickerAsHost($this->user)
        ->call('startEditing')
        ->call('selectVenue', $venue->id)
        ->assertDispatched('place-selected', function (string $name, array $params) use ($venue) {
            return $params['locationId'] === $venue->id
                && $params['isVenue'] === true
                && $params['candidateKey'] === null
                && $params['label'] === 'Board Cafe';
        })
        ->assertSet('locationConfirmed', true)
        ->assertSet('candidateKey', null)
        ->assertSee('Board Cafe')
        ->assertDontSee(__('location.content_place_created_on_save'));

    expect(Location::count())->toBe($count);
});

it('shows error for non-existent venue selection', function () {
    Livewire::test(VenuePicker::class)
        ->call('startEditing')
        ->call('selectVenue', '00000000-0000-0000-0000-000000000000')
        ->assertHasErrors('venueQuery');
});

it('searches venues and returns results', function () {
    Location::factory()->create([
        'name' => 'Board Game Cafe',
        'city' => 'Berlin',
        'is_verified' => true,
        'venue_type' => VenueType::Cafe,
        'latitude' => 52.52,
        'longitude' => 13.41,
    ]);

    Livewire::test(VenuePicker::class)
        ->set('guestCell', Geohash::tilePrefix(52.52, 13.41, 5))
        ->call('startEditing')
        ->set('venueQuery', 'Board')
        ->call('searchVenues')
        ->assertSet('venueSearchPerformed', true)
        ->assertSee('Board Game Cafe');
});

// ── Mode switching ────────────────────────────────────────

it('switches between the venue and the place mode', function () {
    Livewire::test(VenuePicker::class)
        ->call('startEditing')
        ->assertSet('mode', 'venue')
        ->assertSeeHtml('wire:click="switchMode(\'place\')"')
        ->call('switchMode', 'place')
        ->assertSet('mode', 'place')
        ->assertSee(__('location.action_add_place'))
        ->assertSeeHtml('wire:click="searchPlace"')
        ->call('switchMode', 'venue')
        ->assertSet('mode', 'venue');
});

it('ignores invalid mode values', function () {
    Livewire::test(VenuePicker::class)
        ->call('startEditing')
        ->call('switchMode', 'invalid')
        ->assertSet('mode', 'venue');
});

it('searches on Enter, and never submits the session form the picker sits in', function () {
    // The picker is rendered inside the host's create and edit forms. Livewire
    // adds no .prevent to a keydown handler, so an Enter in a search box would
    // otherwise fall through to the browser's implicit submission of that form.
    Livewire::test(VenuePicker::class)
        ->call('startEditing')
        ->assertSeeHtml('wire:keydown.enter.prevent="searchVenues"')
        ->assertDontSeeHtml('wire:keydown.enter="')
        ->call('switchMode', 'place')
        ->assertSeeHtml('wire:keydown.enter.prevent="searchPlace"')
        ->assertDontSeeHtml('wire:keydown.enter="');
});

// ── Add a place ───────────────────────────────────────────

it('requires a name before searching the geocoder', function () {
    pickerFakeNothing();

    Livewire::test(VenuePicker::class)
        ->call('startEditing')
        ->call('switchMode', 'place')
        ->set('placeAddress', 'Torstraße 1')
        ->call('searchPlace')
        ->assertHasErrors('placeName')
        ->assertSet('placeSearchPerformed', false);

    Http::assertNothingSent();
});

it('makes one geocoder search for name, address and city in the default country, and shows at most five candidates', function () {
    pickerFakeSearch(pickerManyResults(7));
    $count = Location::count();

    $component = Livewire::test(VenuePicker::class)
        ->call('startEditing')
        ->call('switchMode', 'place')
        ->set('placeName', 'Café Berlin')
        ->set('placeAddress', 'Torstraße 1')
        ->set('placeCity', 'Berlin')
        ->call('searchPlace')
        ->assertSet('placeSearchPerformed', true)
        ->assertSee(__('location.content_place_candidates'))
        ->assertSee('Place 0')
        ->assertSee('Place 4')
        ->assertSeeHtml('wire:click="chooseCandidate(4)"')
        ->assertDontSee('Place 5')
        ->assertDontSeeHtml('wire:click="chooseCandidate(5)"');

    Http::assertSentCount(1);
    $query = pickerSentQuery(0);
    expect($query['q'])->toBe('Café Berlin, Torstraße 1, Berlin')
        ->and($query['countrycodes'])->toBe('de')
        // The state holds text to show and a key — never the candidates' place data.
        ->and($component->instance()->candidates)->toHaveCount(5)
        ->and(array_keys($component->instance()->candidates[0]))->toBe(['name', 'display_name'])
        ->and($component->instance()->candidateKey)->toBeNull()
        ->and(Location::count())->toBe($count);
});

it('defaults the country to the home area of the host, and searches that country', function () {
    $city = City::factory()->create(['city' => 'Wien', 'country' => 'AUT']);
    $this->user->forceFill(['home_city_id' => $city->id])->save();
    pickerFakeSearch([]);

    pickerAsHost($this->user)
        ->call('startEditing')
        ->call('switchMode', 'place')
        ->assertSet('placeCountry', 'AUT')
        ->assertSeeHtml('<option value="AUT" selected>')
        ->set('placeName', 'Café Wien')
        ->call('searchPlace');

    expect(pickerSentQuery(0)['countrycodes'])->toBe('at');
    Http::assertSentCount(1);
});

it('defaults the country to Germany when the host has no home area', function () {
    pickerAsHost($this->user)
        ->call('startEditing')
        ->call('switchMode', 'place')
        ->assertSet('placeCountry', 'DEU')
        ->assertSeeHtml('<option value="DEU" selected>');
});

it('defaults the country to Germany for nobody signed in', function () {
    Livewire::test(VenuePicker::class)
        ->call('startEditing')
        ->call('switchMode', 'place')
        ->assertSet('placeCountry', 'DEU');
});

it('choosing a candidate holds it server-side and emits a key, not a row', function () {
    pickerFakeSearch([pickerCafeResult()]);
    $count = Location::count();

    $component = pickerAsHost($this->user)
        ->call('startEditing')
        ->call('switchMode', 'place')
        ->set('placeName', 'Café Berlin')
        ->call('searchPlace')
        ->assertSee('Café Berlin')
        ->assertSee('Café Berlin, Torstraße 1, Mitte, Berlin, Deutschland')
        ->call('chooseCandidate', 0)
        ->assertDispatched('place-selected', function (string $name, array $params) {
            return str_starts_with($params['candidateKey'], 'venue-candidate:')
                && $params['label'] === 'Café Berlin'
                && $params['isVenue'] === false
                && $params['locationId'] === null
                && $params['address'] === null;
        })
        ->assertSet('locationConfirmed', true)
        ->assertSet('locationId', null)
        ->assertSet('editing', false)
        // The confirmed state says what will happen, and what players will see.
        ->assertSee(__('location.content_place_created_on_save'))
        ->assertSee(__('location.content_preview_area'))
        ->assertDontSeeHtml('wire:click="chooseCandidate(0)"');

    $key = $component->instance()->candidateKey;

    expect($key)->toMatch('/^venue-candidate:[0-9a-f]{32}$/')
        // The ONE candidate the host chose is what the save will resolve.
        ->and(app(VenueIntakeService::class)->candidate($key, $this->user->getKey()))->toBe([pickerCafeCandidate()])
        ->and(app(VenueIntakeService::class)->candidate($key, User::factory()->create()->getKey()))->toBeNull()
        ->and($component->instance()->disclosurePreview)->toBe(['level' => 'area', 'address' => null])
        ->and(Location::count())->toBe($count);
});

it('refuses a candidate whose search results have expired', function () {
    pickerFakeSearch([pickerCafeResult()]);
    $count = Location::count();

    // The server-held search list lives thirty minutes; a choice after that
    // finds nothing to choose, writes nothing and asks for the search again.
    $component = pickerAsHost($this->user)
        ->call('startEditing')
        ->call('switchMode', 'place')
        ->set('placeName', 'Café Berlin')
        ->call('searchPlace');

    $this->travel(31)->minutes();

    $component
        ->call('chooseCandidate', 0)
        ->assertHasErrors('placeName')
        ->assertNotDispatched('place-selected')
        ->assertSet('locationConfirmed', false)
        ->assertDontSeeHtml('wire:click="chooseCandidate(0)"');

    Http::assertSentCount(1);
    expect(Location::count())->toBe($count);
});

it('a search that finds nothing offers the typed name, and that choice creates nothing', function () {
    pickerFakeSearch([]);
    $count = Location::count();

    $component = pickerAsHost($this->user)
        ->call('startEditing')
        ->call('switchMode', 'place')
        ->set('placeName', 'My Spot')
        ->set('placeAddress', '12 Side St')
        ->set('placeCity', 'Berlin')
        ->call('searchPlace')
        ->assertSee(__('location.content_no_place_matches'))
        ->assertSeeHtml('wire:click="useTypedName"')
        ->call('useTypedName')
        ->assertDispatched('place-selected', function (string $name, array $params) {
            return str_starts_with($params['candidateKey'], 'venue-candidate:')
                && $params['label'] === 'My Spot'
                && $params['isVenue'] === false
                && $params['locationId'] === null
                && $params['address'] === '12 Side St, Berlin';
        })
        ->assertSet('locationConfirmed', true)
        ->assertNotSet('candidateKey', null)
        ->assertSee('My Spot')
        ->assertSee('12 Side St, Berlin')
        ->assertSee(__('location.content_place_created_on_save'));

    $key = $component->instance()->candidateKey;

    // An empty list is a stored value: the save resolves it with the typed name.
    expect(app(VenueIntakeService::class)->candidate($key, $this->user->getKey()))->toBe([])
        ->and(Location::count())->toBe($count);
});

it('offers the typed name even when the candidates are all wrong', function () {
    pickerFakeSearch([pickerCafeResult()]);

    pickerAsHost($this->user)
        ->call('startEditing')
        ->call('switchMode', 'place')
        ->set('placeName', 'Café Berlin')
        ->call('searchPlace')
        ->assertSeeHtml('wire:click="chooseCandidate(0)"')
        ->assertSeeHtml('wire:click="useTypedName"');
});

it('refuses a typed place whose address line would overflow the parent form, where the host typed it', function (int $addressLength, int $cityLength, string $refused) {
    // The parent form carries the address as one text — the street and the
    // city — capped at 255 characters, and it shows no error for that field: a
    // longer line used to fail its save with nothing on screen.
    pickerAsHost($this->user)
        ->call('startEditing')
        ->call('switchMode', 'place')
        ->set('placeName', 'My Spot')
        ->set('placeAddress', str_repeat('a', $addressLength))
        ->set('placeCity', str_repeat('b', $cityLength))
        ->call('useTypedName')
        ->assertHasErrors([$refused])
        ->assertNotDispatched('place-selected')
        ->assertSet('locationConfirmed', false);
})->with([
    'a street over 200 characters' => [201, 50, 'placeAddress'],
    'a city over 50 characters' => [200, 51, 'placeCity'],
]);

it('passes on the longest address line it accepts, under the parent form\'s cap', function () {
    $address = str_repeat('a', 200);
    $city = str_repeat('b', 50);

    pickerAsHost($this->user)
        ->call('startEditing')
        ->call('switchMode', 'place')
        ->set('placeName', 'My Spot')
        ->set('placeAddress', $address)
        ->set('placeCity', $city)
        ->call('useTypedName')
        ->assertHasNoErrors()
        // 200 + ", " + 50: the parent's rule for that line admits at most 255.
        ->assertDispatched('place-selected', function (string $name, array $params) use ($address, $city): bool {
            return $params['address'] === $address.', '.$city;
        })
        ->assertSet('locationConfirmed', true);
});

// ── Removal ───────────────────────────────────────────────

it('dispatches location-removed and clears a stored venue', function () {
    $venue = Location::factory()->create([
        'is_verified' => true,
        'name' => 'Test Venue',
        'city' => 'Berlin',
        'latitude' => 52.52,
        'longitude' => 13.41,
    ]);

    Livewire::test(VenuePicker::class, ['locationId' => $venue->id])
        ->call('removeLocation')
        ->assertDispatched('location-removed')
        ->assertSet('locationId', null)
        ->assertSet('candidateKey', null)
        ->assertSet('label', '')
        ->assertSet('locationConfirmed', false)
        ->assertSee(__('venues.action_choose_venue'));
});

it('dispatches location-removed and clears a pending place too', function () {
    pickerFakeSearch([pickerCafeResult()]);

    $component = pickerAsHost($this->user)
        ->call('startEditing')
        ->call('switchMode', 'place')
        ->set('placeName', 'Café Berlin')
        ->call('searchPlace')
        ->call('chooseCandidate', 0);
    expect($component->instance()->candidateKey)->not->toBeNull();

    $component
        ->call('removeLocation')
        ->assertDispatched('location-removed')
        ->assertSet('locationId', null)
        ->assertSet('candidateKey', null)
        ->assertSet('label', '')
        ->assertSet('pendingAddress', null)
        ->assertSet('locationConfirmed', false)
        ->assertDontSee(__('location.content_place_created_on_save'));
});

it('drops the selection when the parent reports the key expired', function () {
    pickerFakeSearch([pickerCafeResult()]);

    pickerAsHost($this->user)
        ->call('startEditing')
        ->call('switchMode', 'place')
        ->set('placeName', 'Café Berlin')
        ->call('searchPlace')
        ->call('chooseCandidate', 0)
        ->dispatch('place-selection-expired')
        ->assertSet('candidateKey', null)
        ->assertSet('label', '')
        ->assertSet('locationConfirmed', false)
        ->assertSet('editing', false)
        // The parent already cleared its side; nothing is announced back.
        ->assertNotDispatched('location-removed')
        // And the host starts over from an empty picker: the choose control is on the page.
        ->assertSee(__('venues.action_choose_venue'))
        ->assertSeeHtml('wire:click="startEditing"');
});

// ── Location Instructions ────────────────────────────────

it('dispatches instructions-updated on change', function () {
    Livewire::test(VenuePicker::class)
        ->set('locationInstructions', 'Ring buzzer 3')
        ->assertDispatched('location-instructions-updated', function (string $name, array $params) {
            return $params['instructions'] === 'Ring buzzer 3';
        });
});

it('pre-fills instructions from mount parameter', function () {
    Livewire::test(VenuePicker::class, ['locationInstructions' => 'Back entrance'])
        ->assertSet('locationInstructions', 'Back entrance');
});

it('emits initial instructions on mount when non-empty', function () {
    Livewire::test(VenuePicker::class, ['locationInstructions' => 'Use side door'])
        ->assertDispatched('location-instructions-updated', function (string $name, array $params) {
            return $params['instructions'] === 'Use side door';
        });
});

// ── Guest Location Event (regression) ────────────────────

it('stores guest location when guest-location-updated is dispatched without throwing BadMethodCallException', function () {
    // Regression for a trait-method alias that registered a second, private
    // #[On('guest-location-updated')] listener named syncGuestLocation, which
    // threw BadMethodCallException when the event fired. The listener now
    // lives once, on the trait; the picker overrides only its after-hook.
    Livewire::test(VenuePicker::class)
        ->call('startEditing')
        ->dispatch('guest-location-updated', cell: 'u33dc', source: 'browser')
        ->assertSet('guestCell', 'u33dc')
        ->assertSet('guestLocationSource', 'browser')
        ->assertHasNoErrors();
});

it('auto-triggers a venue search when guest location arrives while editing', function () {
    Location::factory()->create([
        'name' => 'Nearby Cafe',
        'city' => 'Berlin',
        'is_verified' => true,
        'venue_type' => VenueType::Cafe,
        'latitude' => 52.52,
        'longitude' => 13.41,
    ]);

    Livewire::test(VenuePicker::class)
        ->call('startEditing')
        ->dispatch('guest-location-updated', cell: 'u33dc', source: 'browser')
        ->assertSet('venueSearchPerformed', true)
        ->assertSee('Nearby Cafe');
});

// ── Cancel editing ────────────────────────────────────────

it('restores confirmed state on cancel', function () {
    $venue = Location::factory()->create([
        'is_verified' => true,
        'name' => 'Existing Venue',
        'city' => 'Berlin',
        'latitude' => 52.52,
        'longitude' => 13.41,
    ]);

    Livewire::test(VenuePicker::class, ['locationId' => $venue->id])
        ->call('startEditing')
        ->call('cancelEditing')
        ->assertSet('locationConfirmed', true)
        ->assertSet('editing', false);
});

it('keeps a pending place when editing is cancelled', function () {
    pickerFakeSearch([pickerCafeResult()]);

    $component = pickerAsHost($this->user)
        ->call('startEditing')
        ->call('switchMode', 'place')
        ->set('placeName', 'Café Berlin')
        ->call('searchPlace')
        ->call('chooseCandidate', 0);
    $key = $component->instance()->candidateKey;

    $component
        ->call('startEditing')
        ->call('switchMode', 'place')
        ->call('cancelEditing')
        ->assertSet('editing', false)
        ->assertSet('locationConfirmed', true)
        ->assertSet('candidateKey', $key)
        ->assertSee('Café Berlin');
});

it('abandoning a search leaves nothing behind', function () {
    pickerFakeSearch([pickerCafeResult()]);
    $count = Location::count();

    pickerAsHost($this->user)
        ->call('startEditing')
        ->call('switchMode', 'place')
        ->set('placeName', 'Café Berlin')
        ->call('searchPlace')
        ->call('cancelEditing')
        ->assertSet('locationConfirmed', false)
        ->assertSet('candidateKey', null)
        ->assertNotDispatched('place-selected');

    expect(Location::count())->toBe($count);
});

// ── Disclosure-Consequence Preview (T08) ─────────────────

it('shows the full-address preview for a verified commercial venue', function () {
    $venue = Location::factory()->create([
        'is_verified' => true,
        'venue_type' => VenueType::Cafe,
        'name' => 'Board Cafe',
        'address' => '123 Main St',
        'city' => 'Berlin',
        'postal_code' => '10115',
    ]);

    $component = Livewire::test(VenuePicker::class, ['locationId' => $venue->id]);

    // The computed resolves the stranger preview level via the disclosure service.
    $preview = $component->instance()->disclosurePreview;
    expect($preview['level'])->toBe('exact')
        ->and($preview['address'])->toBe('123 Main St, 10115 Berlin');

    // The view renders the consequence line with the full address.
    $component->assertSee(__('location.content_preview_heading'))
        ->assertSee(__('location.content_preview_exact', ['address' => '123 Main St, 10115 Berlin']));
});

it('shows the in-your-area preview for a private address', function () {
    $private = Location::factory()->create([
        'is_verified' => false,
        'venue_type' => null,
        'name' => 'My Apartment',
        'address' => '123 Main St',
        'city' => 'Berlin',
    ]);

    $component = Livewire::test(VenuePicker::class, ['locationId' => $private->id]);

    $preview = $component->instance()->disclosurePreview;
    expect($preview['level'])->toBe('area')
        ->and($preview['address'])->toBeNull();

    $component->assertSee(__('location.content_preview_heading'))
        ->assertSee(__('location.content_preview_area'))
        // The exact-address line must NOT appear for a private location.
        ->assertDontSee(__('location.content_preview_exact', ['address' => '123 Main St']));
});

it('shows the in-your-area preview for a verified "other" venue type', function () {
    // VenueType::Other is intentionally excluded from commercial types — a
    // verified 'other' is treated as private for stranger disclosure.
    $other = Location::factory()->create([
        'is_verified' => true,
        'venue_type' => VenueType::Other,
        'name' => 'Clubhouse',
        'address' => '5 Side St',
        'city' => 'Berlin',
    ]);

    $component = Livewire::test(VenuePicker::class, ['locationId' => $other->id]);

    $preview = $component->instance()->disclosurePreview;
    expect($preview['level'])->toBe('area')
        ->and($preview['address'])->toBeNull();

    $component->assertSee(__('location.content_preview_area'))
        ->assertDontSee(__('location.content_preview_exact', ['address' => '5 Side St']));
});

it('does not render the preview before a location is confirmed', function () {
    // No location selected → no preview.
    Livewire::test(VenuePicker::class)
        ->assertDontSee(__('location.content_preview_heading'))
        ->assertDontSee(__('location.content_preview_area'))
        ->assertDontSee(__('location.content_preview_exact', ['address' => '']));
});

it('updates the preview when switching from a private to a verified venue', function () {
    $private = Location::factory()->create([
        'is_verified' => false,
        'venue_type' => null,
        'city' => 'Berlin',
    ]);
    $venue = Location::factory()->create([
        'is_verified' => true,
        'venue_type' => VenueType::Cafe,
        'name' => 'Board Cafe',
        'address' => '123 Main St',
        'city' => 'Berlin',
        'latitude' => 52.52,
        'longitude' => 13.41,
    ]);

    $component = Livewire::test(VenuePicker::class, ['locationId' => $private->id])
        ->assertSee(__('location.content_preview_area'));

    // Switch to the verified venue.
    $component->call('startEditing')
        ->call('selectVenue', $venue->id)
        ->assertSee(__('location.content_preview_exact', ['address' => $venue->fresh()->fullAddress()]));
});

it('renders the preview with an aria-hidden decorative icon', function () {
    // Decorative icons must carry aria-hidden per the a11y convention.
    $venue = Location::factory()->create([
        'is_verified' => true,
        'venue_type' => VenueType::Cafe,
        'name' => 'Board Cafe',
        'address' => '123 Main St',
        'city' => 'Berlin',
    ]);

    Livewire::test(VenuePicker::class, ['locationId' => $venue->id])
        // Assert the PREVIEW's decorative icon specifically (the `visibility`
        // icon from the disclosure-preview block), not just any aria-hidden icon
        // on the page — the broad assertion would pass even if the preview
        // failed to render, as long as any other decorative icon appeared.
        ->assertSeeHtml('>visibility</span>');
});
