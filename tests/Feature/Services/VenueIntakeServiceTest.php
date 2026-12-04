<?php

use App\Exceptions\VenueCandidateUnavailable;
use App\Models\City;
use App\Models\Location;
use App\Models\User;
use App\Services\VenueIntakeService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Traits\CapturesLogRecords;

uses(CapturesLogRecords::class);

//
// VenueIntakeService (D357, D358, D366; M086/S05-T02): the only creator of
// venue rows. A search never writes; the host's chosen candidate is kept
// server-side under a key bound to the member; the place is resolved only when
// the parent saves — by OSM identity, then the legacy place_id, then exact name
// and address — over every row including merged tombstones.
//
// One Http::fake callback per test: callbacks stack, a second one never
// replaces the first (KNOWLEDGE L417).
//
// Hub-fixture serialization: see serializeCityRegistryWrites() in tests/Pest.php.
// The hub link creates one registry row with a fixed slug and a fixed OSM id.
beforeEach(function () {
    serializeCityRegistryWrites();
    Cache::flush();
    $this->captureLogRecords();

    $this->service = app(VenueIntakeService::class);
    $this->host = User::factory()->create();

    /** The café candidate stored for the host: what the picker hands the parent form. */
    $this->cafeKey = fn (): string => $this->service->storeCandidates([intakeCafeCandidate()], $this->host->getKey());
});

// ── Fixtures ──────────────────────────────────────────────────────────────

/**
 * The Nominatim /search body for one café: node 240109033, amenity/cafe,
 * Torstraße 1, Berlin, legacy place_id 258812410.
 *
 * @return array<string, mixed>
 */
function intakeCafeResult(): array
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
 * What GeocodingService::searchPlaces() makes of intakeCafeResult(): the
 * candidate as the intake stores and resolves it.
 *
 * @return array<string, mixed>
 */
function intakeCafeCandidate(): array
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
 * The Nominatim /reverse body for the city-level object the café's cell
 * resolves to: Berlin, relation 62422.
 *
 * @return array<string, mixed>
 */
function intakeBerlinReverse(): array
{
    return [
        'osm_type' => 'relation',
        'osm_id' => 62422,
        'lat' => '52.5173885',
        'lon' => '13.3951309',
        'name' => 'Berlin',
        'display_name' => 'Berlin, Deutschland',
        'address' => ['city' => 'Berlin', 'country_code' => 'de'],
        'addresstype' => 'city',
        'category' => 'boundary',
        'type' => 'administrative',
        'extratags' => ['wikidata' => 'Q64'],
    ];
}

/**
 * Answer the one /search the intake makes, and refuse any other request.
 */
function intakeFakeSearch(array $body): void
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
 * Answer the hub link's /reverse lookups with the next body, in call order,
 * and refuse any other request. The registry soft-fails a reverse lookup, so
 * a refused request surfaces as a missing link — pair this with
 * Http::assertSentCount() to know what was actually asked.
 */
function intakeFakeReverse(array ...$bodies): void
{
    Http::fake(function (HttpRequest $request) use (&$bodies) {
        if (str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/reverse') && $bodies !== []) {
            return Http::response(array_shift($bodies), 200);
        }

        throw new RuntimeException('Unexpected request while linking a place: '.$request->method().' '.$request->uri());
    });
}

/**
 * Fail the test on any request at all: the code under test must stay offline.
 * The registry swallows the refusal, so always follow with Http::assertNothingSent().
 */
function intakeFakeNothing(string $reason): void
{
    Http::fake(function (HttpRequest $request) use ($reason) {
        throw new RuntimeException($reason.' (still requested: '.$request->method().' '.$request->uri().')');
    });
}

/**
 * The query string of a recorded request, as it was sent.
 *
 * @return array<string, string>
 */
function intakeSentQuery(int $index): array
{
    $recorded = Http::recorded();
    parse_str((string) parse_url($recorded[$index][0]->url(), PHP_URL_QUERY), $query);

    return $query;
}

// ── searchPlaceCandidates ─────────────────────────────────────────────────

describe('searchPlaceCandidates', function () {
    it('makes one search for name, address and city, restricted by the alpha-3 country', function () {
        intakeFakeSearch([intakeCafeResult()]);

        $candidates = $this->service->searchPlaceCandidates(' Café Berlin ', 'Torstraße 1', 'Berlin', 'DEU', $this->host);

        expect($candidates)->toBe([intakeCafeCandidate()]);
        Http::assertSentCount(1);

        $query = intakeSentQuery(0);

        expect($query['q'])->toBe('Café Berlin, Torstraße 1, Berlin')
            ->and($query['countrycodes'])->toBe('de')
            ->and($this->logRecord('venue_intake.search')['context'])->toBe([
                'user_id' => $this->host->getKey(),
                'candidate_count' => 1,
            ]);
    });

    it('omits a part that was not given, and searches everywhere without a country', function () {
        intakeFakeSearch([]);

        $this->service->searchPlaceCandidates('Café Berlin', null, '', null);

        expect(intakeSentQuery(0)['q'])->toBe('Café Berlin')
            ->and(intakeSentQuery(0))->not->toHaveKey('countrycodes');
    });

    it('comes back as an empty list, not an error, when the geocoder fails', function () {
        Http::fake(fn () => Http::response('Server Error', 500));

        expect($this->service->searchPlaceCandidates('Café Berlin', null, null, 'DEU'))->toBe([]);
        Http::assertSentCount(1);
    });
});

// ── candidate keys ────────────────────────────────────────────────────────

describe('candidate keys', function () {
    it('stores the list under a random 32-hex key bound to the member, and reads it back only for that member', function () {
        $key = $this->service->storeCandidates([intakeCafeCandidate()], $this->host->getKey());

        expect($key)->toMatch('/^venue-candidate:[0-9a-f]{32}$/')
            ->and($this->service->candidate($key, $this->host->getKey()))->toBe([intakeCafeCandidate()])
            ->and($this->service->candidate($key, User::factory()->create()->getKey()))->toBeNull()
            ->and($this->service->candidate($key))->toBeNull()
            ->and($this->service->storeCandidates([intakeCafeCandidate()], $this->host->getKey()))->not->toBe($key);
    });

    it('keeps a list for thirty minutes and no longer', function () {
        $key = $this->service->storeCandidates([intakeCafeCandidate()], $this->host->getKey());

        $this->travel(29)->minutes();
        expect($this->service->candidate($key, $this->host->getKey()))->toBe([intakeCafeCandidate()]);

        $this->travel(2)->minutes();
        expect($this->service->candidate($key, $this->host->getKey()))->toBeNull();
    });

    it('reads a stored empty list as a value and an unknown key as missing', function () {
        $empty = $this->service->storeCandidates([], $this->host->getKey());

        expect($this->service->candidate($empty, $this->host->getKey()))->toBe([])
            ->and($this->service->candidate('venue-candidate:'.str_repeat('0', 32), $this->host->getKey()))->toBeNull()
            ->and($this->service->candidate('geocode:places:some-other-key', $this->host->getKey()))->toBeNull();
    });

    it('drops entries that are not geocoder places', function () {
        $key = $this->service->storeCandidates([['name' => 'not a place'], intakeCafeCandidate(), 'nope'], $this->host->getKey());

        expect($this->service->candidate($key, $this->host->getKey()))->toBe([intakeCafeCandidate()]);
    });
});

// ── resolveOrCreatePlace: matching ────────────────────────────────────────

describe('resolveOrCreatePlace: matching', function () {
    it('returns the row that carries the candidate’s OSM identity, writes nothing and makes no request', function () {
        intakeFakeNothing('An identity match must stay offline.');
        $existing = Location::factory()->inCity(City::factory()->create())->create([
            'name' => 'Café Berlin',
            'osm_type' => 'N',
            'osm_id' => 240109033,
            'osm_class' => 'amenity',
        ]);

        $location = $this->service->resolveOrCreatePlace(($this->cafeKey)(), $this->host);

        expect($location->is($existing))->toBeTrue()
            ->and($location->wasRecentlyCreated)->toBeFalse()
            ->and(Location::count())->toBe(1)
            ->and($this->logRecord('venue_intake.created'))->toBeNull()
            ->and($this->logRecord('venue_intake.resolved')['context'])->toBe([
                'location_id' => $existing->getKey(),
                'user_id' => $this->host->getKey(),
                'basis' => 'identity',
                'tombstone_id' => null,
                'identity_claimed' => false,
                'coordinates_adopted' => false,
            ]);
        Http::assertNothingSent();
    });

    it('resolves a candidate whose place is a merged tombstone to the survivor, gives it the identity and creates nothing', function () {
        intakeFakeNothing('A tombstone match must stay offline.');
        $survivor = Location::factory()->create(['name' => 'Café Berlin Mitte', 'latitude' => null, 'longitude' => null]);
        $tombstone = Location::factory()->mergedInto($survivor)->create([
            'name' => 'Café Berlin',
            'osm_type' => 'N',
            'osm_id' => 240109033,
            'osm_class' => 'amenity',
        ]);

        $location = $this->service->resolveOrCreatePlace(($this->cafeKey)(), $this->host);

        expect($location->is($survivor))->toBeTrue()
            ->and($location->fresh()->osm_type)->toBe('N')
            ->and($location->fresh()->osm_id)->toBe(240109033)
            ->and($location->fresh()->osm_class)->toBe('amenity')
            ->and($location->fresh()->wikidata_id)->toBe('Q1234567')
            ->and(Location::withoutGlobalScope('unmerged')->count())->toBe(2)
            ->and($this->logRecord('venue_intake.created'))->toBeNull()
            ->and($this->logRecord('venue_intake.resolved')['context'])->toBe([
                'location_id' => $survivor->getKey(),
                'user_id' => $this->host->getKey(),
                'basis' => 'identity',
                'tombstone_id' => $tombstone->getKey(),
                'identity_claimed' => true,
                'coordinates_adopted' => true,
            ]);
        Http::assertNothingSent();
    });

    it('follows a chain of tombstones to its end', function () {
        intakeFakeNothing('A tombstone chain must stay offline.');
        $survivor = Location::factory()->create(['name' => 'Café Berlin', 'latitude' => null, 'longitude' => null]);
        $hop = Location::factory()->mergedInto($survivor)->create(['name' => 'Café Berlin (old)']);
        $tombstone = Location::factory()->mergedInto($hop)->create([
            'name' => 'Café Berlin (older)',
            'osm_type' => 'N',
            'osm_id' => 240109033,
            'osm_class' => 'amenity',
        ]);

        $location = $this->service->resolveOrCreatePlace(($this->cafeKey)(), $this->host);

        expect($location->is($survivor))->toBeTrue()
            ->and($this->logRecord('venue_intake.resolved')['context']['tombstone_id'])->toBe($tombstone->getKey());
        Http::assertNothingSent();
    });

    it('matches a legacy row by its place_id and gives it the candidate’s identity', function () {
        intakeFakeNothing('A legacy match must stay offline.');
        $legacy = Location::factory()->create([
            'name' => 'Café Berlin',
            'place_id' => '258812410',
            'latitude' => null,
            'longitude' => null,
        ]);

        $location = $this->service->resolveOrCreatePlace(($this->cafeKey)(), $this->host);

        expect($location->is($legacy))->toBeTrue()
            ->and($location->fresh()->osm_id)->toBe(240109033)
            ->and($location->fresh()->place_id)->toBe('258812410')
            ->and(Location::count())->toBe(1)
            ->and($this->logRecord('venue_intake.resolved')['context']['basis'])->toBe('place_id')
            ->and($this->logRecord('venue_intake.resolved')['context']['identity_claimed'])->toBeTrue();
        Http::assertNothingSent();
    });

    it('matches an exact name, address and city whatever the case and the whitespace', function () {
        intakeFakeNothing('A name-and-address match must stay offline.');
        $existing = Location::factory()->create([
            'name' => "  Café   BERLIN\t",
            'address' => ' torstraße 1 ',
            'city' => 'Berlin',
            'latitude' => null,
            'longitude' => null,
        ]);

        $location = $this->service->resolveOrCreatePlace(($this->cafeKey)(), $this->host);

        expect($location->is($existing))->toBeTrue()
            ->and($location->fresh()->osm_id)->toBe(240109033)
            ->and(Location::count())->toBe(1)
            ->and($this->logRecord('venue_intake.resolved')['context'])->toBe([
                'location_id' => $existing->getKey(),
                'user_id' => $this->host->getKey(),
                'basis' => 'name_address',
                'tombstone_id' => null,
                'identity_claimed' => true,
                'coordinates_adopted' => true,
            ]);
        Http::assertNothingSent();
    });

    it('leaves the identity of a row that already carries one', function () {
        intakeFakeNothing('A name-and-address match must stay offline.');
        $existing = Location::factory()->create([
            'name' => 'Café Berlin',
            'address' => 'Torstraße 1',
            'city' => 'Berlin',
            'osm_type' => 'W',
            'osm_id' => 999,
            'osm_class' => 'amenity',
            'latitude' => null,
            'longitude' => null,
        ]);

        $location = $this->service->resolveOrCreatePlace(($this->cafeKey)(), $this->host);

        expect($location->is($existing))->toBeTrue()
            ->and($location->fresh()->osm_type)->toBe('W')
            ->and($location->fresh()->osm_id)->toBe(999)
            ->and($this->logRecord('venue_intake.resolved')['context']['basis'])->toBe('name_address')
            ->and($this->logRecord('venue_intake.resolved')['context']['identity_claimed'])->toBeFalse();
        Http::assertNothingSent();
    });

    it('uses the row another save created for the same place when it loses the race to it', function () {
        intakeFakeNothing('A lost race is settled by a read, not a request.');
        $rivalId = (string) Str::uuid();
        $armed = true;

        // The rival lands between the identity match (which finds nothing)
        // and the write: the insert that follows violates the unique index,
        // the savepoint rolls back, and the row that won is read instead.
        DB::listen(function (QueryExecuted $query) use (&$armed, $rivalId): void {
            if (! $armed || ! str_contains($query->sql, '"osm_type"')) {
                return;
            }

            $armed = false;

            DB::table('locations')->insert([
                'id' => $rivalId,
                'name' => 'Café Berlin (rival)',
                'osm_type' => 'N',
                'osm_id' => 240109033,
                'osm_class' => 'amenity',
                'source' => 'venue',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $location = $this->service->resolveOrCreatePlace(($this->cafeKey)(), $this->host);

        expect($location->getKey())->toBe($rivalId)
            ->and($location->wasRecentlyCreated)->toBeFalse()
            ->and(Location::count())->toBe(1)
            ->and($this->logRecord('venue_intake.created'))->toBeNull()
            ->and($this->logRecord('venue_intake.resolved')['context']['basis'])->toBe('identity');
        Http::assertNothingSent();
    });
});

// ── resolveOrCreatePlace: refusals ────────────────────────────────────────

describe('resolveOrCreatePlace: refusals', function () {
    it('refuses a key issued to another member and writes nothing', function () {
        intakeFakeNothing('A foreign key must be refused before any request.');
        $key = $this->service->storeCandidates([intakeCafeCandidate()], User::factory()->create()->getKey());

        expect(fn () => $this->service->resolveOrCreatePlace($key, $this->host))->toThrow(VenueCandidateUnavailable::class)
            ->and(Location::count())->toBe(0);
        Http::assertNothingSent();
    });

    it('refuses an expired key and writes nothing', function () {
        $key = ($this->cafeKey)();
        $this->travel(31)->minutes();

        expect(fn () => $this->service->resolveOrCreatePlace($key, $this->host))->toThrow(VenueCandidateUnavailable::class)
            ->and(Location::count())->toBe(0);
    });

    it('refuses to create a place without a name', function () {
        $empty = $this->service->storeCandidates([], $this->host->getKey());
        $nameless = $this->service->storeCandidates([array_merge(intakeCafeCandidate(), ['name' => ''])], $this->host->getKey());

        expect(fn () => $this->service->resolveOrCreatePlace($empty, $this->host))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $this->service->resolveOrCreatePlace($empty, $this->host, '   '))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $this->service->resolveOrCreatePlace($nameless, $this->host))->toThrow(InvalidArgumentException::class)
            ->and(Location::count())->toBe(0);
    });
});

// ── resolveOrCreatePlace: creation ────────────────────────────────────────

describe('resolveOrCreatePlace: creation', function () {
    it('creates one suggested row from the candidate, with its identity and source venue, and links it to its hub', function () {
        intakeFakeReverse(intakeBerlinReverse());

        $location = $this->service->resolveOrCreatePlace(($this->cafeKey)(), $this->host);

        $berlin = City::query()->where('slug', 'berlin')->firstOrFail();

        expect($location->wasRecentlyCreated)->toBeTrue()
            ->and($location->source)->toBe('venue')
            ->and($location->name)->toBe('Café Berlin')
            ->and($location->address)->toBe('Torstraße 1')
            ->and($location->city)->toBe('Berlin')
            ->and($location->postal_code)->toBe('10119')
            ->and($location->country)->toBe('DEU')
            ->and((float) $location->latitude)->toEqual(52.5288)
            ->and((float) $location->longitude)->toEqual(13.3994)
            ->and($location->osm_type)->toBe('N')
            ->and($location->osm_id)->toBe(240109033)
            ->and($location->osm_class)->toBe('amenity')
            ->and($location->wikidata_id)->toBe('Q1234567')
            ->and($location->place_id)->toBeNull()
            ->and($location->fresh()->is_verified)->toBeFalse()
            ->and($location->slug)->toBeNull()
            ->and($location->venueStatus())->toBe('suggested')
            ->and($location->city_id)->toBe($berlin->getKey())
            ->and(Location::count())->toBe(1)
            ->and($this->logRecord('venue_intake.resolved'))->toBeNull()
            ->and($this->logRecord('venue_intake.created')['context'])->toBe([
                'location_id' => $location->getKey(),
                'user_id' => $this->host->getKey(),
                'basis' => 'candidate',
                'has_identity' => true,
                'has_coordinates' => true,
            ]);
        Http::assertSentCount(1);
    });

    it('saves the typed name and address as a place without coordinates when the geocoder found nothing', function () {
        intakeFakeNothing('A typed place has no coordinates to resolve.');
        $key = $this->service->storeCandidates([], $this->host->getKey());

        $location = $this->service->resolveOrCreatePlace($key, $this->host, ' Café Berlin ', ' Torstraße 1 ');

        expect($location->wasRecentlyCreated)->toBeTrue()
            ->and($location->source)->toBe('venue')
            ->and($location->name)->toBe('Café Berlin')
            ->and($location->address)->toBe('Torstraße 1')
            ->and($location->city)->toBeNull()
            ->and($location->latitude)->toBeNull()
            ->and($location->longitude)->toBeNull()
            ->and($location->osm_id)->toBeNull()
            ->and($location->venueStatus())->toBe('suggested')
            ->and($location->city_id)->toBeNull()
            ->and(Location::count())->toBe(1)
            ->and($this->logRecord('venue_intake.fallback_no_coordinates')['context'])->toBe([
                'location_id' => $location->getKey(),
                'user_id' => $this->host->getKey(),
            ])
            ->and($this->logRecord('venue_intake.created')['context']['basis'])->toBe('typed_text');
        Http::assertNothingSent();
    });

    it('finds the place a host typed earlier when a candidate for it is saved later, and gives the typed row what it lacks', function () {
        // The first host's lookup failed soft, so the place was saved as typed,
        // without coordinates. The only request of this test is the hub lookup
        // of the place once it has them.
        intakeFakeReverse(intakeBerlinReverse());
        $typedKey = $this->service->storeCandidates([], $this->host->getKey());

        $typed = $this->service->resolveOrCreatePlace($typedKey, $this->host, 'Café Berlin', 'Torstraße 1, Berlin');

        // The pickers fold the typed city into the address text; the row keeps them apart.
        expect($typed->address)->toBe('Torstraße 1')
            ->and($typed->city)->toBe('Berlin')
            ->and($typed->latitude)->toBeNull();
        Http::assertNothingSent();

        // The second host's search succeeds: the same place, by name, address and city.
        $other = User::factory()->create();
        $candidateKey = $this->service->storeCandidates([intakeCafeCandidate()], $other->getKey());

        $resolved = $this->service->resolveOrCreatePlace($candidateKey, $other);

        $resolved->refresh();

        expect($resolved->is($typed))->toBeTrue()
            ->and($resolved->wasRecentlyCreated)->toBeFalse()
            ->and($resolved->name)->toBe('Café Berlin')
            // What the typed row lacked: the identity, the position, and the hub they place it in.
            ->and($resolved->osm_id)->toBe(240109033)
            ->and($resolved->osm_class)->toBe('amenity')
            ->and($resolved->latitude)->toBe('52.5288000')
            ->and($resolved->longitude)->toBe('13.3994000')
            ->and($resolved->postal_code)->toBe('10119')
            ->and($resolved->country)->toBe('DEU')
            ->and($resolved->city_id)->toBe(City::query()->where('slug', 'berlin')->value('id'))
            ->and(Location::count())->toBe(1)
            ->and($this->logRecord('venue_intake.resolved')['context'])->toBe([
                'location_id' => $typed->getKey(),
                'user_id' => $other->getKey(),
                'basis' => 'name_address',
                'tombstone_id' => null,
                'identity_claimed' => true,
                'coordinates_adopted' => true,
            ]);

        // One created line for the whole place — the typed row's own, from before.
        $createdLines = array_values(array_filter(
            $this->logRecords(),
            fn (array $record): bool => $record['message'] === 'venue_intake.created',
        ));

        expect($createdLines)->toHaveCount(1)
            ->and($createdLines[0]['context']['location_id'])->toBe($typed->getKey());
        Http::assertSentCount(1);
    });

    it('writes the created line only once the enclosing save has committed', function () {
        intakeFakeNothing('A committed save is offline too.');
        $key = $this->service->storeCandidates([], $this->host->getKey());

        DB::transaction(fn () => $this->service->resolveOrCreatePlace($key, $this->host, 'Café Berlin', 'Torstraße 1'));

        expect(Location::count())->toBe(1)
            ->and($this->logRecord('venue_intake.created')['context']['basis'])->toBe('typed_text');
    });

    it('leaves neither a row nor a created line when the enclosing save is rolled back', function () {
        intakeFakeNothing('A rolled-back save is offline too.');
        $key = $this->service->storeCandidates([], $this->host->getKey());

        try {
            DB::transaction(function () use ($key): void {
                $this->service->resolveOrCreatePlace($key, $this->host, 'Café Berlin', 'Torstraße 1');

                // The parent's save is refused after the place became a row —
                // the agreement lock on an edit form, for instance.
                throw new RuntimeException('save refused');
            });
        } catch (RuntimeException) {
            // The refusal is the parent's to handle; what matters is what it left behind.
        }

        expect(Location::count())->toBe(0)
            ->and($this->logRecord('venue_intake.created'))->toBeNull()
            ->and($this->logRecord('venue_intake.fallback_no_coordinates'))->toBeNull();
    });

    it('reuses the typed place for an identical typed place instead of creating a second one', function () {
        intakeFakeNothing('A typed place has no coordinates to resolve.');
        $key = $this->service->storeCandidates([], $this->host->getKey());

        $first = $this->service->resolveOrCreatePlace($key, $this->host, 'Café Berlin', 'Torstraße 1');
        $second = $this->service->resolveOrCreatePlace($key, $this->host, 'café   berlin', 'torstraße 1');

        expect($second->is($first))->toBeTrue()
            ->and(Location::count())->toBe(1)
            ->and($this->logRecord('venue_intake.resolved')['context']['basis'])->toBe('name_address');
    });
});

// ── the hub link ──────────────────────────────────────────────────────────

describe('the hub link', function () {
    it('links a matched row that has coordinates but no hub', function () {
        intakeFakeReverse(intakeBerlinReverse());
        $existing = Location::factory()->create([
            'name' => 'Café Berlin',
            'osm_type' => 'N',
            'osm_id' => 240109033,
            'osm_class' => 'amenity',
        ]);

        $location = $this->service->resolveOrCreatePlace(($this->cafeKey)(), $this->host);

        expect($location->is($existing))->toBeTrue()
            ->and($location->city_id)->toBe(City::query()->where('slug', 'berlin')->value('id'));
        Http::assertSentCount(1);
    });

    it('saves the place without a hub when the hub lookup fails', function () {
        intakeFakeReverse(['error' => 'Unable to geocode']);

        $location = $this->service->resolveOrCreatePlace(($this->cafeKey)(), $this->host);

        expect($location->exists)->toBeTrue()
            ->and($location->city_id)->toBeNull()
            ->and(City::count())->toBe(0)
            ->and($this->logRecord('cityhub.resolve_failed')['context']['reason'])->toBe('no_result');
        Http::assertSentCount(1);
    });

    it('runs once the save has committed, outside its transaction', function () {
        intakeFakeReverse(intakeBerlinReverse());

        // The transaction level at which the link's registry write runs.
        $levelOfTheRegistryWrite = null;
        DB::listen(function (QueryExecuted $query) use (&$levelOfTheRegistryWrite): void {
            if (str_starts_with(strtolower($query->sql), 'insert') && str_contains($query->sql, '"cities"')) {
                $levelOfTheRegistryWrite ??= DB::transactionLevel();
            }
        });

        $levelBeforeTheSave = DB::transactionLevel();

        $location = DB::transaction(fn () => $this->service->resolveOrCreatePlace(($this->cafeKey)(), $this->host));

        // The save's transaction is over when the registry writes: the link holds
        // none of its locks across the geocoder call, and a lost city race can
        // re-read the row that won (CityRegistryService::findOrCreateCanonical).
        expect($levelOfTheRegistryWrite)->toBe($levelBeforeTheSave)
            ->and($location->city_id)->toBe(City::query()->where('slug', 'berlin')->value('id'));
    });

    it('is dropped with a save that is rolled back, and makes no geocoder call', function () {
        intakeFakeReverse(intakeBerlinReverse());
        $key = ($this->cafeKey)();

        try {
            DB::transaction(function () use ($key): void {
                $this->service->resolveOrCreatePlace($key, $this->host);

                throw new RuntimeException('save refused');
            });
        } catch (RuntimeException) {
            // The refusal is the parent's to handle.
        }

        expect(Location::count())->toBe(0)
            ->and(City::count())->toBe(0);
        Http::assertNothingSent();
    });

    it('never logs a name or an address', function () {
        // One callback: the search answers with the café, the hub link with Berlin.
        $bodies = [intakeCafeResult(), intakeBerlinReverse()];
        Http::fake(function () use (&$bodies) {
            return Http::response(array_shift($bodies), 200);
        });

        $this->service->searchPlaceCandidates('Café Berlin', 'Torstraße 1', 'Berlin', 'DEU', $this->host);
        $this->service->resolveOrCreatePlace(($this->cafeKey)(), $this->host);
        $this->service->resolveOrCreatePlace(($this->cafeKey)(), $this->host);
        $typed = $this->service->storeCandidates([], $this->host->getKey());
        $this->service->resolveOrCreatePlace($typed, $this->host, 'Brettspielhaus', 'Hauptstraße 5');

        $records = array_values(array_filter(
            $this->logRecords(),
            fn (array $record): bool => str_starts_with($record['message'], 'venue_intake.'),
        ));

        expect(array_column($records, 'message'))->toBe([
            'venue_intake.search',
            'venue_intake.created',
            'venue_intake.resolved',
            'venue_intake.created',
            'venue_intake.fallback_no_coordinates',
        ]);

        $dumped = (string) json_encode($records, JSON_UNESCAPED_UNICODE);

        foreach (['Caf', 'Berlin', 'Torstraße', 'Brettspielhaus', 'Hauptstraße', 'Q1234567', '258812410'] as $needle) {
            expect($dumped)->not->toContain($needle);
        }

        Http::assertSentCount(2);
    });
});
