<?php

use App\Models\City;
use App\Models\CityAlias;
use App\Models\CityCell;
use App\Models\Location;
use App\Services\CityMergeService;
use App\Services\CityRegistryService;
use App\Services\SeoCacheService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Traits\CapturesLogRecords;

uses(CapturesLogRecords::class);

//
// CityRegistryService (D359, D366): the single write authority for city
// registry identity. A hub is one canonical city — the OpenStreetMap object
// a reverse lookup resolves to — never a cluster of typed text. Saving a
// Location writes nothing here and never calls the geocoder; an intake flow
// links a location through linkToCity(), which resolves the location's cell
// once and keeps the answer in city_cells.
//
// Geohashes are pinned literals (Geohash::tilePrefix at authoring time):
//   Berlin centroid 52.5173885/13.3951309 -> u33d
//   Berlin venue 52.52/13.405             -> cell u33dc, centre 52.54/13.43
//   Munich venue 48.1351/11.582           -> cell u281z
//
// One Http::fake callback per test: callbacks stack, a second one never
// replaces the first (KNOWLEDGE L417).
//
// Hub-fixture serialization: see serializeCityRegistryWrites() in tests/Pest.php.
// Resolves a hub, writes its cell and, in two cases, a second hub — all fixed keys.
beforeEach(function () {
    serializeCityRegistryWrites();
    Cache::flush();
    $this->captureLogRecords();
});

/**
 * One element of what GeocodingService::reverseCity() returns: Berlin.
 */
function canonicalLookup(array $overrides = []): array
{
    return array_merge([
        'osm_type' => 'relation',
        'osm_id' => 62422,
        'osm_class' => 'boundary',
        'wikidata_id' => 'Q64',
        'name' => 'Berlin',
        'country_code' => 'DEU',
        'latitude' => 52.5173885,
        'longitude' => 13.3951309,
    ], $overrides);
}

/**
 * The Nominatim /reverse body for one city-level object.
 */
function canonicalNominatimBody(string $name, string $countryCode, int $osmId, string $lat, string $lon): array
{
    return [
        'osm_type' => 'relation',
        'osm_id' => $osmId,
        'lat' => $lat,
        'lon' => $lon,
        'name' => $name,
        'display_name' => $name.', Deutschland',
        'address' => ['city' => $name, 'country_code' => $countryCode],
        'addresstype' => 'city',
        'category' => 'boundary',
        'type' => 'administrative',
        'extratags' => ['wikidata' => 'Q64'],
    ];
}

/**
 * Answer each /reverse lookup with the next body, in call order, and throw
 * on any other request, so an unexpected call fails the test.
 */
function canonicalFakeReverse(array ...$bodies): void
{
    // No return type: Http::response() answers with a promise.
    Http::fake(function (HttpRequest $request) use (&$bodies) {
        if (str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/reverse') && $bodies !== []) {
            return Http::response(array_shift($bodies), 200);
        }

        throw new RuntimeException('Unexpected request while resolving a city: '.$request->method().' '.$request->uri());
    });
}

/**
 * Fail the test on any request at all: the code under test must stay offline.
 */
function canonicalFakeRefusesEveryRequest(string $reason): void
{
    Http::fake(function (HttpRequest $request) use ($reason) {
        throw new RuntimeException($reason.' (still requested: '.$request->method().' '.$request->uri().')');
    });
}

function canonicalLocation(float $latitude, float $longitude, array $overrides = []): Location
{
    return Location::factory()->create(array_merge([
        'city' => 'Berlin',
        'country' => 'DEU',
        'latitude' => $latitude,
        'longitude' => $longitude,
    ], $overrides));
}

describe('a saved Location', function () {
    it('creates no hub and makes no request, when it is created and when it moves', function () {
        canonicalFakeRefusesEveryRequest('Saving a Location must not call the geocoder.');

        $location = canonicalLocation(52.5200, 13.4050);
        $location->update(['city' => 'Hamburg', 'latitude' => 53.5511, 'longitude' => 9.9937]);

        expect(City::count())->toBe(0)
            ->and(CityCell::count())->toBe(0)
            ->and($location->fresh()->city_id)->toBeNull();

        Http::assertNothingSent();
    });
});

describe('findOrCreateCanonical', function () {
    it('creates a city with the bare slug of its name, its identity and its centroid', function () {
        $city = app(CityRegistryService::class)->findOrCreateCanonical(canonicalLookup());

        expect($city->wasRecentlyCreated)->toBeTrue()
            ->and($city->slug)->toBe('berlin')
            ->and($city->city)->toBe('Berlin')
            ->and($city->country)->toBe('DEU')
            ->and($city->curation_state)->toBe('discovered')
            ->and($city->osm_type)->toBe('R')
            ->and($city->osm_id)->toBe(62422)
            ->and($city->osm_class)->toBe('boundary')
            ->and($city->wikidata_id)->toBe('Q64')
            ->and($city->hasCanonicalIdentity())->toBeTrue()
            ->and($city->latitude)->toBe('52.5173885')
            ->and($city->longitude)->toBe('13.3951309')
            ->and($city->geohash_4)->toBe('u33d')
            ->and($city->region_prefix)->toBe('u33');
    });

    it('is the same row for the same OSM object, whatever the text', function () {
        $service = app(CityRegistryService::class);

        $first = $service->findOrCreateCanonical(canonicalLookup());
        $again = $service->findOrCreateCanonical(canonicalLookup(['name' => 'BERLIN', 'wikidata_id' => null]));

        expect($again->is($first))->toBeTrue()
            ->and($again->city)->toBe('Berlin')
            ->and($again->wikidata_id)->toBe('Q64')
            ->and(City::count())->toBe(1);
    });

    it('claims a legacy row that holds the slug of its name in its country, keeping slug and curation', function () {
        $legacy = City::factory()->create([
            'slug' => 'berlin',
            'city' => 'Berlin',
            'country' => 'DEU',
            'region_prefix' => 'u33',
            'featured' => true,
            'curation_state' => 'curated',
        ]);

        expect($legacy->hasCanonicalIdentity())->toBeFalse();

        $city = app(CityRegistryService::class)->findOrCreateCanonical(canonicalLookup());

        expect($city->is($legacy))->toBeTrue()
            ->and($city->wasRecentlyCreated)->toBeFalse()
            ->and($city->slug)->toBe('berlin')
            ->and($city->featured)->toBeTrue()
            ->and($city->curation_state)->toBe('curated')
            ->and($city->hasCanonicalIdentity())->toBeTrue()
            ->and($city->osm_id)->toBe(62422)
            ->and($city->geohash_4)->toBe('u33d')
            ->and(City::count())->toBe(1);
    });

    it('leaves a legacy row of another country alone and takes the OSM id as its slug suffix', function () {
        // Production's `vienna` row carries the wrong country (D359); an
        // interactive claim must not absorb it on a name alone.
        City::factory()->create(['slug' => 'vienna', 'city' => 'Vienna', 'country' => 'DEU']);

        $city = app(CityRegistryService::class)->findOrCreateCanonical(canonicalLookup(['name' => 'Vienna', 'country_code' => 'AUT', 'osm_id' => 61568]));

        expect($city->slug)->toBe('vienna-61568')
            ->and($city->country)->toBe('AUT')
            ->and(City::query()->where('slug', 'vienna')->value('osm_id'))->toBeNull()
            ->and(City::count())->toBe(2);
    });

    it('takes the OSM id as its slug suffix when another city holds the bare slug', function () {
        City::factory()->canonical(['slug' => 'frankfurt', 'city' => 'Frankfurt', 'osm_id' => 1])->create();

        $city = app(CityRegistryService::class)->findOrCreateCanonical(canonicalLookup(['name' => 'Frankfurt', 'osm_id' => 2]));

        expect($city->slug)->toBe('frankfurt-2');
    });

    it('refuses a lookup that does not identify a locatable object', function (array $lookup) {
        expect(fn () => app(CityRegistryService::class)->findOrCreateCanonical($lookup))
            ->toThrow(InvalidArgumentException::class);

        expect(City::count())->toBe(0);
    })->with([
        'no OSM id' => [canonicalLookup(['osm_id' => null])],
        'no OSM class' => [canonicalLookup(['osm_class' => null])],
        'no name' => [canonicalLookup(['name' => null])],
        'no coordinates' => [canonicalLookup(['latitude' => null])],
    ]);
});

describe('searchByName', function () {
    it('finds a registry city by its normalised name, and writes nothing', function () {
        $city = City::factory()->canonical(['city' => 'München', 'slug' => 'munchen'])->create();
        $before = City::count();

        $found = app(CityRegistryService::class)->searchByName('Muenchen');

        expect($found->first()?->is($city))->toBeTrue()
            ->and(City::count())->toBe($before);
    });

    it('answers a close match by similarity when no name matches exactly', function () {
        City::factory()->canonical(['city' => 'Braunschweig', 'slug' => 'braunschweig'])->create();

        // A typo is no exact match; the trigram tier still finds the city.
        $found = app(CityRegistryService::class)->searchByName('Braunschwig');

        expect($found->pluck('city')->all())->toContain('Braunschweig');
    });
    it('never lists a hidden city', function () {
        City::factory()->canonical(['city' => 'Geheimstadt', 'slug' => 'geheimstadt', 'hidden' => true])->create();

        expect(app(CityRegistryService::class)->searchByName('Geheimstadt'))->toBeEmpty();
    });

    it('answers nothing for a query under two characters, before any query runs', function () {
        City::factory()->canonical(['city' => 'Berlin', 'slug' => 'berlin'])->create();

        expect(app(CityRegistryService::class)->searchByName('B'))->toBeEmpty();
    });

    it('respects its limit, best match first', function () {
        City::factory()->canonical(['city' => 'Berlin', 'slug' => 'berlin'])->create();
        City::factory()->canonical(['city' => 'Bern', 'slug' => 'bern'])->create();

        $found = app(CityRegistryService::class)->searchByName('Berlin', 1);

        expect($found)->toHaveCount(1)
            ->and($found->first()->city)->toBe('Berlin');
    });
});

describe('resolveForCell', function () {
    it('asks the geocoder once per cell, for the cell centre, and keeps the answer', function () {
        canonicalFakeReverse(canonicalNominatimBody('Berlin', 'de', 62422, '52.5173885', '13.3951309'));

        $service = app(CityRegistryService::class);
        $city = $service->resolveForCell('u33dc');

        expect($city?->slug)->toBe('berlin')
            ->and(CityCell::query()->where('geohash', 'u33dc')->value('city_id'))->toBe($city->id);

        // The geocoder's own cache must not be what answers the second call.
        Cache::flush();

        expect($service->resolveForCell('u33dc')?->is($city))->toBeTrue();

        Http::assertSentCount(1);
        Http::assertSent(function (HttpRequest $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            // The centre of u33dc, cut to two decimals — never the venue's own position.
            return $query === ['lat' => '52.54', 'lon' => '13.43', 'zoom' => '10', 'format' => 'jsonv2', 'addressdetails' => '1', 'extratags' => '1', 'namedetails' => '1'];
        });
    });

    it('answers nothing, stores nothing and logs the cell when the geocoder finds no city', function () {
        canonicalFakeReverse(['error' => 'Unable to geocode']);

        expect(app(CityRegistryService::class)->resolveForCell('u33dc'))->toBeNull()
            ->and(CityCell::count())->toBe(0)
            ->and(City::count())->toBe(0);

        $record = $this->logRecord('cityhub.resolve_failed');

        expect($record)->not->toBeNull();

        // The cell string is the only location data in the line.
        expect($record['context'])->toBe(['cell' => 'u33dc', 'reason' => 'no_result', 'exception' => null])
            ->and($record['level_name'])->toBe('WARNING');

        Http::assertSentCount(1);
    });

    it('soft-fails the same way when the geocoder throws', function () {
        canonicalFakeRefusesEveryRequest('geocoder down');

        expect(app(CityRegistryService::class)->resolveForCell('u33dc'))->toBeNull()
            ->and(CityCell::count())->toBe(0)
            ->and(City::count())->toBe(0);

        $record = $this->logRecord('cityhub.resolve_failed');

        expect($record)->not->toBeNull();
        expect($record['context'])->toBe(['cell' => 'u33dc', 'reason' => 'exception', 'exception' => RuntimeException::class]);
    });

    it('refuses a cell that is not five base-32 characters', function (string $cell) {
        canonicalFakeRefusesEveryRequest('An invalid cell must not reach the geocoder.');

        expect(fn () => app(CityRegistryService::class)->resolveForCell($cell))
            ->toThrow(InvalidArgumentException::class);

        Http::assertNothingSent();
    })->with([
        'four characters' => ['u33d'],
        'six characters' => ['u33dca'],
        'upper case' => ['U33DC'],
        'outside the alphabet' => ['u33da'],
    ]);
});

describe('linkToCity', function () {
    it('links a location to the canonical city of its cell, and links again without a request', function () {
        canonicalFakeReverse(canonicalNominatimBody('Berlin', 'de', 62422, '52.5173885', '13.3951309'));

        $service = app(CityRegistryService::class);
        $location = canonicalLocation(52.5200, 13.4050);

        $linked = $service->linkToCity($location);

        $city = City::query()->where('slug', 'berlin')->firstOrFail();

        expect($location->fresh()->city_id)->toBe($city->id)
            ->and($linked?->is($city))->toBeTrue()
            ->and($location->city_id)->toBe($city->id)
            ->and($location->city()->first()?->is($city))->toBeTrue()
            ->and($city->locations()->count())->toBe(1)
            ->and(CityCell::query()->where('city_id', $city->id)->pluck('geohash')->all())->toBe(['u33dc']);

        $service->linkToCity($location);

        expect(City::count())->toBe(1)
            ->and(CityCell::count())->toBe(1);

        Http::assertSentCount(1);
    });

    it('moves a location to the city of its new cell and flushes both hubs and the cities sitemap', function () {
        canonicalFakeReverse(
            canonicalNominatimBody('Berlin', 'de', 62422, '52.5173885', '13.3951309'),
            canonicalNominatimBody('München', 'de', 62428, '48.1375', '11.5750'),
        );

        $service = app(CityRegistryService::class);

        $location = canonicalLocation(52.5200, 13.4050);
        $service->linkToCity($location);
        $service->linkToCity(canonicalLocation(48.1351, 11.5820));

        $berlin = City::query()->where('slug', 'berlin')->firstOrFail();

        // SlugService expands ü to ue: München slugs to muenchen.
        // (CityNormalizer::key folds it to munchen — another algorithm, for
        // matching, never for URLs.)
        $muenchen = City::query()->where('slug', 'muenchen')->firstOrFail();

        $location->update(['latitude' => 48.1351, 'longitude' => 11.5820]);

        // Seeded after every save: a Location save flushes the sitemap itself.
        Cache::set('city-hubs:summary:berlin', ['status' => 'ok', 'summary' => null]);
        Cache::set('city-hubs:summary:muenchen', ['status' => 'ok', 'summary' => null]);
        app(SeoCacheService::class)->setSitemap('cities', '<test>xml</test>');
        app(SeoCacheService::class)->setIndex('<sitemapindex>test</sitemapindex>');

        $service->linkToCity($location);

        expect($location->fresh()->city_id)->toBe($muenchen->id)
            ->and($berlin->fresh()->locations()->count())->toBe(0)
            ->and(Cache::get('city-hubs:summary:berlin'))->toBeNull()
            ->and(Cache::get('city-hubs:summary:muenchen'))->toBeNull()
            ->and(app(SeoCacheService::class)->getSitemap('cities'))->toBeNull()
            ->and(app(SeoCacheService::class)->getIndex())->toBeNull();

        Http::assertSentCount(2);
    });

    it('links nothing and makes no request for a location without coordinates', function () {
        canonicalFakeRefusesEveryRequest('A location without coordinates has no cell to resolve.');

        $location = canonicalLocation(52.5200, 13.4050);
        $location->update(['latitude' => null, 'longitude' => null]);

        expect(app(CityRegistryService::class)->linkToCity($location))->toBeNull()
            ->and($location->fresh()->city_id)->toBeNull()
            ->and(City::count())->toBe(0)
            ->and(CityCell::count())->toBe(0);

        Http::assertNothingSent();
    });

    it('leaves the link as it is when the cell does not resolve', function () {
        canonicalFakeReverse(['error' => 'Unable to geocode']);

        $hub = City::factory()->create(['slug' => 'berlin', 'city' => 'Berlin']);
        $location = Location::factory()->inCity($hub)->create(['latitude' => 52.5200, 'longitude' => 13.4050]);

        expect(app(CityRegistryService::class)->linkToCity($location))->toBeNull()
            ->and($location->fresh()->city_id)->toBe($hub->id)
            ->and($hub->hasCanonicalIdentity())->toBeFalse()
            ->and(CityCell::count())->toBe(0)
            ->and($this->logRecord('cityhub.resolve_failed')['context']['reason'])->toBe('no_result');
    });

    it('refuses a location that was never saved, before any request', function () {
        canonicalFakeRefusesEveryRequest('An unsaved location must be refused before any request.');

        $location = Location::factory()->make(['latitude' => 52.5200, 'longitude' => 13.4050]);

        expect(fn () => app(CityRegistryService::class)->linkToCity($location))
            ->toThrow(InvalidArgumentException::class);

        Http::assertNothingSent();
    });
});

describe('a merge', function () {
    it("moves the merged hub's cells to the survivor without a request", function () {
        canonicalFakeRefusesEveryRequest('A merge must not resolve anything.');

        $survivor = City::factory()->canonical(['slug' => 'munchen', 'city' => 'München'])->create();
        $merged = City::factory()->canonical(['slug' => 'munchen-u28', 'city' => 'Muenchen'])->create();
        $survivor->cells()->create(['geohash' => 'u281z']);
        $merged->cells()->createMany([['geohash' => 'u281x'], ['geohash' => 'u281y']]);

        app(CityMergeService::class)->merge($merged, $survivor);

        expect(CityCell::query()->where('city_id', $merged->id)->count())->toBe(0)
            ->and(CityCell::query()->where('city_id', $survivor->id)->orderBy('geohash')->pluck('geohash')->all())->toBe(['u281x', 'u281y', 'u281z'])
            ->and(app(CityRegistryService::class)->resolveForCell('u281y')?->is($survivor))->toBeTrue();

        Http::assertNothingSent();
    });
});

describe('the registry schema', function () {
    it('keeps the OSM triple unique among identified rows and lets legacy rows coexist', function () {
        City::factory()->count(2)->create();
        City::factory()->canonical(['slug' => 'berlin', 'city' => 'Berlin', 'osm_id' => 62422])->create();

        $secondRowForTheSameObject = fn () => City::factory()
            ->canonical(['slug' => 'berlin-oh', 'city' => 'Berlin', 'osm_id' => 62422, 'latitude' => 52.45, 'longitude' => 13.52])
            ->create();

        // A savepoint, so the refused insert does not poison this test's own transaction.
        expect(fn () => DB::transaction($secondRowForTheSameObject))
            ->toThrow(UniqueConstraintViolationException::class);

        expect(City::count())->toBe(3)
            ->and(City::query()->where('osm_id', 62422)->count())->toBe(1)
            ->and(City::query()->whereNull('osm_id')->count())->toBe(2);
    });
});

//
// Names per language (D390). OpenStreetMap calls München "Munich" in English
// and "München" in German; the registry keeps both on the hub and teaches
// the alias book every spelling the hub was not keyed on.
//

/**
 * The lookup GeocodingService returns for Munich, names included.
 *
 * @param  array<string, mixed>  $overrides
 */
function localizedMunichLookup(array $overrides = []): array
{
    return array_merge([
        'osm_type' => 'relation',
        'osm_id' => 62428,
        'osm_class' => 'boundary',
        'wikidata_id' => 'Q1726',
        'name' => 'München',
        'names' => ['en' => 'Munich', 'de' => 'München'],
        'country_code' => 'DEU',
        'latitude' => 48.1375,
        'longitude' => 11.575,
    ], $overrides);
}

describe('names per language', function () {
    it('gives a new hub its names and teaches the alias book the names it was not keyed on', function () {
        $city = app(CityRegistryService::class)->findOrCreateCanonical(localizedMunichLookup());

        // SlugService spells the umlaut out (muenchen); CityNormalizer folds it
        // (munchen) — which is why the typed forms need the alias book.
        expect($city->slug)->toBe('muenchen')
            ->and($city->displayNames())->toEqual(['en' => 'Munich', 'de' => 'München'])
            ->and($city->displayName('de'))->toBe('München')
            ->and($city->displayName('en'))->toBe('Munich')
            // The aliases the hub learned: only the English name — its own
            // name and slug already answer to "München" and "Muenchen".
            ->and(CityAlias::query()->where('city_id', $city->id)->pluck('alias', 'normalized_key')->all())
            ->toBe(['munich' => 'Munich'])
            ->and(CityAlias::query()->where('normalized_key', 'munich')->value('source'))->toBe('canonical');
    });

    it('gives a legacy hub keyed on a translation its names, and a typed translation then finds it without a request', function () {
        canonicalFakeRefusesEveryRequest('A typed translation must resolve in the registry.');

        // The production shape: a row typed as "Munich" before the hub had an identity.
        $legacy = City::factory()->create(['slug' => 'munich', 'city' => 'Munich', 'country' => 'DEU']);

        $row = app(CityRegistryService::class)->adoptCanonical($legacy, localizedMunichLookup());

        expect($row->fresh()->displayNames())->toEqual(['en' => 'Munich', 'de' => 'München'])
            ->and(CityAlias::query()->where('normalized_key', 'munchen')->value('city_id'))->toBe($row->id)
            ->and(app(CityRegistryService::class)->searchByName('München', 1)->first()?->is($row))->toBeTrue()
            ->and(app(CityRegistryService::class)->searchByName('Muenchen', 1)->first()?->is($row))->toBeTrue();

        Http::assertNothingSent();
    });

    it('never overwrites a name an admin curated', function () {
        $legacy = City::factory()->create([
            'slug' => 'munich',
            'city' => 'Munich',
            'country' => 'DEU',
            'display_name' => ['de' => 'München (Landeshauptstadt)'],
        ]);

        $row = app(CityRegistryService::class)->adoptCanonical($legacy, localizedMunichLookup());

        expect($row->fresh()->displayNames())->toEqual([
            'de' => 'München (Landeshauptstadt)',
            'en' => 'Munich',
        ]);
    });

    it('leaves an alias key another hub holds alone', function () {
        $berlin = createHubCity('Berlin', 52.5173885, 13.3951309);
        CityAlias::query()->create(['normalized_key' => 'munich', 'city_id' => $berlin->id, 'alias' => 'Munich', 'source' => 'merge']);

        $city = app(CityRegistryService::class)->findOrCreateCanonical(localizedMunichLookup());

        expect(CityAlias::query()->where('normalized_key', 'munich')->pluck('city_id')->all())->toBe([$berlin->id])
            ->and(CityAlias::query()->where('city_id', $city->id)->count())->toBe(0);
    });

    it('changes nothing for a lookup from a cache written before names existed', function () {
        $legacy = City::factory()->create(['slug' => 'munchen', 'city' => 'München', 'country' => 'DEU']);

        $row = app(CityRegistryService::class)->adoptCanonical($legacy, Arr::except(localizedMunichLookup(), ['names']));

        expect($row->fresh()->displayNames())->toBe([])
            ->and(CityAlias::query()->count())->toBe(0);
    });

    it('finds a hub by a typed translation with no alias at all, by its display name', function () {
        canonicalFakeRefusesEveryRequest('A display name must resolve in the registry.');

        createHubCity('Munich', 48.1351, 11.5820, ['slug' => 'munich', 'display_name' => ['de' => 'München']]);

        expect(app(CityRegistryService::class)->searchByName('Münc', 1)->first()?->slug)->toBe('munich');
    });

    it('names a hub that was identified before names existed, and only once', function () {
        $hub = createHubCity('Munich', 48.1351, 11.5820, ['slug' => 'munich', 'osm_type' => 'R', 'osm_id' => 62428, 'wikidata_id' => 'Q1726']);

        $registry = app(CityRegistryService::class);
        $first = $registry->fillLocalizedName($hub, localizedMunichLookup());

        expect($first)->toBe(['named' => true, 'aliases' => 1])
            ->and($hub->fresh()->displayNames())->toEqual(['en' => 'Munich', 'de' => 'München'])
            ->and(CityAlias::query()->where('normalized_key', 'munchen')->value('city_id'))->toBe($hub->id)
            ->and($registry->fillLocalizedName($hub, localizedMunichLookup()))->toBe(['named' => false, 'aliases' => 0]);
    });

    it('refuses to name a hub with a lookup that names another city', function () {
        $hub = createHubCity('Berlin', 52.5173885, 13.3951309, ['osm_type' => 'R', 'osm_id' => 62422]);

        expect(fn () => app(CityRegistryService::class)->fillLocalizedName($hub, localizedMunichLookup()))
            ->toThrow(InvalidArgumentException::class);
    });
});
