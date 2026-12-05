<?php

use App\Enums\DashboardSection;
use App\Jobs\UpdateUserDiscoveryCache;
use App\Models\City;
use App\Models\CityCell;
use App\Models\Location;
use App\Models\User;
use App\Services\CityDirectoryService;
use App\Services\HomeAreaService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Traits\CapturesLogRecords;

uses(CapturesLogRecords::class);

//
// HomeAreaService (D351, D352): the single writer of a member's home area.
// A home area is a city hub plus, optionally, one geohash-5 cell, stored on
// the user row. The most precise thing ever stored is a cell centre; the
// tiles are derived from the stored coordinates; every change does what a
// change of position has always triggered.
//
// Geohashes are pinned literals (Geohash::tilePrefix at authoring time):
//   Berlin centroid 52.5173885/13.3951309 -> tile u33d, cell u33db
//   cell u33d9 centre 52.4926758/13.4252930 (a Kreuzberg point lies in it)
//   cell u33dc centre 52.5366211/13.4252930
//   cell u336u (Spandau) centre 52.5366211/13.2055664, in tile u336
//   Munich centroid 48.1375000/11.5750000 -> cell u281z
//
// One Http::fake callback per test: callbacks stack, a second one never
// replaces the first (KNOWLEDGE L417).
//
// Hub-fixture serialization: see serializeCityRegistryWrites() in tests/Pest.php.
// Several cases hold two hubs with fixed slugs and pinned OSM ids, or write a fixed cell.
beforeEach(function () {
    serializeCityRegistryWrites();
    Cache::flush();
    $this->captureLogRecords();
});

/**
 * The home-area columns of the users table.
 *
 * @return list<string>
 */
function homeAreaColumns(): array
{
    return [
        'home_city_id',
        'home_precision',
        'home_latitude',
        'home_longitude',
        'home_geohash_4',
        'home_geohash_5',
        'home_district',
        'home_source',
        'home_set_at',
    ];
}

/**
 * A member's home columns exactly as the row holds them — raw database
 * values, no cast applied — in the order of homeAreaColumns().
 *
 * @return array<string, string|null>
 */
function homeAreaStored(User $member): array
{
    $row = $member->fresh() ?? throw new RuntimeException('The member row is gone.');

    // array_merge keeps the position of a key from its first array, so the
    // columns come out in homeAreaColumns() order whatever the row's order.
    return array_merge(homeAreaEmptyColumns(), Arr::only($row->getAttributes(), homeAreaColumns()));
}

/**
 * Every home column empty: a member without an area.
 *
 * @return array<string, null>
 */
function homeAreaEmptyColumns(): array
{
    return array_fill_keys(homeAreaColumns(), null);
}

/**
 * What a member on a hub holds, apart from the time the area was set.
 *
 * @return array<string, string|null>
 */
function homeAreaHubColumns(City $city, ?string $source): array
{
    return [
        'home_city_id' => $city->id,
        'home_precision' => 'hub',
        'home_latitude' => '52.5173885',
        'home_longitude' => '13.3951309',
        'home_geohash_4' => 'u33d',
        'home_geohash_5' => 'u33db',
        'home_district' => null,
        'home_source' => $source,
    ];
}

/** Berlin as the registry holds it (D359): OSM relation 62422 with its centroid. */
function homeAreaBerlin(): City
{
    return createHubCity('Berlin', 52.5173885, 13.3951309, [
        'osm_type' => 'R',
        'osm_id' => 62422,
        'osm_class' => 'boundary',
        'wikidata_id' => 'Q64',
    ]);
}

/** Munich as the registry holds it: OSM relation 62578 with its centroid. */
function homeAreaMunich(): City
{
    return createHubCity('Munich', 48.1375, 11.575, [
        'osm_type' => 'R',
        'osm_id' => 62578,
        'osm_class' => 'boundary',
        'wikidata_id' => 'Q1726',
    ]);
}

/**
 * A legacy registry row (pre-D359): a typed name, no identity and no
 * centroid — what production held before the rebuild adopts it.
 */
function homeAreaLegacyCity(string $slug, string $name): City
{
    return City::factory()->create([
        'slug' => $slug,
        'city' => $name,
        'country' => 'DEU',
        'region_prefix' => null,
    ]);
}

/** The Nominatim /reverse body for a city-level object at zoom=10. */
function homeAreaCityBody(string $name, int $osmId, string $wikidata, string $lat, string $lon): array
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

/** The Nominatim /reverse body for a borough at zoom=13. */
function homeAreaDistrictBody(string $name): array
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

/**
 * Answer the two Nominatim /reverse lookups a neighborhood can cost — the
 * city of the cell (zoom=10) and its district (zoom=13) — and throw on any
 * other request, so an unexpected call fails the test. A null district body
 * is a lookup that finds no district.
 */
function homeAreaFakeReverseLookups(array $cityBody, ?array $districtBody): void
{
    // No return type: Http::response() answers with a promise.
    Http::fake(function (HttpRequest $request) use ($cityBody, $districtBody) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        if (str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/reverse')) {
            return match ($query['zoom'] ?? null) {
                '10' => Http::response($cityBody, 200),
                '13' => Http::response($districtBody ?? ['error' => 'Unable to geocode'], 200),
                default => throw new RuntimeException('Unexpected zoom while setting a home area: '.$request->uri()),
            };
        }

        throw new RuntimeException('Unexpected request while setting a home area: '.$request->method().' '.$request->uri());
    });
}

/**
 * Fail the test on any request at all: the code under test must stay offline.
 */
function homeAreaFakeRefusesEveryRequest(): void
{
    Http::fake(function (HttpRequest $request): never {
        throw new RuntimeException('Setting a home area made a request: '.$request->method().' '.$request->uri());
    });
}

/**
 * The query of every request sent so far, in order.
 *
 * @return list<array<string, string>>
 */
function homeAreaSentQueries(): array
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
 * The statements a piece of code wrote to the users table, from a query
 * log taken around it.
 *
 * @param  array<int, array{query: string}>  $log
 * @return list<string>
 */
function homeAreaWritesToUsers(array $log): array
{
    $writes = array_filter(
        $log,
        fn (array $entry): bool => preg_match('/^(update|insert into) "users" /', (string) $entry['query']) === 1,
    );

    return array_values(array_map(fn (array $entry): string => $entry['query'], $writes));
}

describe('setting a hub', function () {
    it('stores the centroid, exactly, with the tiles derived from it', function () {
        $berlin = homeAreaBerlin();
        $member = User::factory()->create();
        Queue::fake();
        $this->travelTo('2026-11-30 12:00:00');

        $area = app(HomeAreaService::class)->setHub($member, $berlin, 'declared');

        // Exactly the centroid, at the column's seven decimals — nothing finer.
        expect(Arr::except(homeAreaStored($member), ['home_set_at']))->toBe(homeAreaHubColumns($berlin, 'declared'))
            ->and(homeAreaStored($member)['home_set_at'])->toBe('2026-11-30 12:00:00');

        expect($area->isNeighborhood())->toBeFalse()
            ->and($area->city->is($berlin))->toBeTrue()
            ->and($area->cityName())->toBe('Berlin')
            ->and($area->districtName())->toBeNull()
            ->and($area->latitude)->toBe(52.5173885)
            ->and($area->longitude)->toBe(13.3951309)
            ->and($area->geohash4)->toBe('u33d')
            ->and($area->geohash5)->toBe('u33db')
            ->and($area->source)->toBe('declared');

        // The caller's instance is in step with the row.
        expect($member->hasHomeArea())->toBeTrue()
            ->and($member->homeArea()?->city->is($berlin))->toBeTrue();

        // Ids and precision only — never a coordinate.
        expect($this->logRecord('home_area.set'))->toBe([
            'message' => 'home_area.set',
            'level_name' => 'INFO',
            'context' => [
                'user_id' => $member->id,
                'city_id' => $berlin->id,
                'precision' => 'hub',
                'source' => 'declared',
            ],
        ]);

        Queue::assertPushed(UpdateUserDiscoveryCache::class, 1);
        Http::assertNothingSent();
    });

    it('stores no coordinates and no tiles while the hub carries no centroid', function () {
        $legacy = homeAreaLegacyCity('berlin', 'Berlin');
        $member = User::factory()->create();
        Queue::fake();

        $area = app(HomeAreaService::class)->setHub($member, $legacy, 'declared');

        expect(Arr::except(homeAreaStored($member), ['home_set_at']))->toBe([
            'home_city_id' => $legacy->id,
            'home_precision' => 'hub',
            'home_latitude' => null,
            'home_longitude' => null,
            'home_geohash_4' => null,
            'home_geohash_5' => null,
            'home_district' => null,
            'home_source' => 'declared',
        ]);

        expect($area->latitude)->toBeNull()
            ->and($area->longitude)->toBeNull()
            ->and($area->geohash4)->toBeNull()
            ->and($area->geohash5)->toBeNull()
            ->and($member->hasHomeArea())->toBeTrue();
    });

    it('replaces a neighborhood entirely, leaving no district behind', function () {
        $berlin = homeAreaBerlin();
        $member = User::factory()->withHomeArea($berlin, 'u33d9')->create();
        $member->forceFill(['home_district' => 'Friedrichshain-Kreuzberg'])->save();
        Queue::fake();

        app(HomeAreaService::class)->setHub($member, $berlin, 'declared');

        expect(Arr::except(homeAreaStored($member), ['home_set_at']))->toBe(homeAreaHubColumns($berlin, 'declared'));
    });
});

describe('setting a neighborhood', function () {
    it('stores the cell centre, exactly, and the district the geocoder returns for it', function () {
        $berlin = homeAreaBerlin();
        $member = User::factory()->withHomeArea($berlin)->create();
        homeAreaFakeReverseLookups(
            homeAreaCityBody('Berlin', 62422, 'Q64', '52.5173885', '13.3951309'),
            homeAreaDistrictBody('Friedrichshain-Kreuzberg'),
        );
        Queue::fake();

        $area = app(HomeAreaService::class)->setNeighborhood($member, $berlin, 'u33d9', 'browser');

        // Exactly the centre of u33d9, at the column's seven decimals — nothing finer.
        expect(Arr::except(homeAreaStored($member), ['home_set_at']))->toBe([
            'home_city_id' => $berlin->id,
            'home_precision' => 'neighborhood',
            'home_latitude' => '52.4926758',
            'home_longitude' => '13.4252930',
            'home_geohash_4' => 'u33d',
            'home_geohash_5' => 'u33d9',
            'home_district' => 'Friedrichshain-Kreuzberg',
            'home_source' => 'browser',
        ]);

        expect($area->isNeighborhood())->toBeTrue()
            ->and($area->cityName())->toBe('Berlin')
            ->and($area->districtName())->toBe('Friedrichshain-Kreuzberg')
            ->and($area->latitude)->toBe(52.4926758)
            ->and($area->longitude)->toBe(13.425293)
            ->and($area->geohash4)->toBe('u33d')
            ->and($area->geohash5)->toBe('u33d9')
            ->and($area->source)->toBe('browser');

        // Two lookups, both for the cell's centre and for nothing finer:
        // the city at two decimals, the district at three.
        expect(homeAreaSentQueries())->toBe([
            ['lat' => '52.49', 'lon' => '13.43', 'zoom' => '10', 'format' => 'jsonv2', 'addressdetails' => '1', 'extratags' => '1', 'namedetails' => '1'],
            ['lat' => '52.493', 'lon' => '13.425', 'zoom' => '13', 'format' => 'jsonv2'],
        ]);

        Queue::assertPushed(UpdateUserDiscoveryCache::class, 1);
    });

    it('stores the cell without a district when the geocoder finds none', function () {
        $berlin = homeAreaBerlin();
        $member = User::factory()->create();
        homeAreaFakeReverseLookups(homeAreaCityBody('Berlin', 62422, 'Q64', '52.5173885', '13.3951309'), null);
        Queue::fake();

        $area = app(HomeAreaService::class)->setNeighborhood($member, $berlin, 'u33dc', 'browser');

        expect(Arr::except(homeAreaStored($member), ['home_set_at']))->toBe([
            'home_city_id' => $berlin->id,
            'home_precision' => 'neighborhood',
            'home_latitude' => '52.5366211',
            'home_longitude' => '13.4252930',
            'home_geohash_4' => 'u33d',
            'home_geohash_5' => 'u33dc',
            'home_district' => null,
            'home_source' => 'browser',
        ]);

        expect($area->districtName())->toBeNull();
        Http::assertSentCount(2);
    });

    it('is refused, and nothing is written, for a cell that resolves to another city', function () {
        $berlin = homeAreaBerlin();
        homeAreaMunich();
        $member = User::factory()->withHomeArea($berlin)->create();
        $before = homeAreaStored($member);
        homeAreaFakeReverseLookups(homeAreaCityBody('Munich', 62578, 'Q1726', '48.1375000', '11.5750000'), homeAreaDistrictBody('Altstadt-Lehel'));
        Queue::fake();

        expect(fn () => app(HomeAreaService::class)->setNeighborhood($member, $berlin, 'u281z', 'browser'))
            ->toThrow(InvalidArgumentException::class, 'another city');

        expect(homeAreaStored($member))->toBe($before);

        // One lookup — the cell's city. Its district was never asked for.
        Http::assertSentCount(1);
        expect($this->logRecord('home_area.set'))->toBeNull();
        Queue::assertNothingPushed();
    });

    it('is refused, and nothing is written, for a cell that resolves to no city', function () {
        $berlin = homeAreaBerlin();
        $member = User::factory()->withHomeArea($berlin)->create();
        $before = homeAreaStored($member);
        homeAreaFakeReverseLookups(['error' => 'Unable to geocode'], homeAreaDistrictBody('Pankow'));

        expect(fn () => app(HomeAreaService::class)->setNeighborhood($member, $berlin, 'u33dc', 'browser'))
            ->toThrow(InvalidArgumentException::class, 'could not be resolved');

        expect(homeAreaStored($member))->toBe($before)
            ->and(CityCell::count())->toBe(0);
        Http::assertSentCount(1);
    });

    it('is refused before any lookup for a malformed cell', function (string $cell) {
        $berlin = homeAreaBerlin();
        $member = User::factory()->withHomeArea($berlin)->create();
        $before = homeAreaStored($member);
        homeAreaFakeRefusesEveryRequest();

        expect(fn () => app(HomeAreaService::class)->setNeighborhood($member, $berlin, $cell, 'browser'))
            ->toThrow(InvalidArgumentException::class);

        expect(homeAreaStored($member))->toBe($before)
            ->and(CityCell::count())->toBe(0);
        Http::assertNothingSent();
    })->with([
        'four characters' => ['u33d'],
        'six characters' => ['u33dc1'],
        'upper case' => ['U33DC'],
        'a letter outside the geohash alphabet' => ['u33da'],
        'empty' => [''],
    ]);
});

describe('clearing an area', function () {
    it('empties every column', function () {
        $berlin = homeAreaBerlin();
        $member = User::factory()->withHomeArea($berlin, 'u33d9')->create();
        expect($member->hasHomeArea())->toBeTrue();
        Queue::fake();

        app(HomeAreaService::class)->clear($member);

        expect(homeAreaStored($member))->toBe(homeAreaEmptyColumns());

        expect($member->hasHomeArea())->toBeFalse()
            ->and($member->homeArea())->toBeNull();

        expect($this->logRecord('home_area.cleared'))->toBe([
            'message' => 'home_area.cleared',
            'level_name' => 'INFO',
            'context' => [
                'user_id' => $member->id,
                'city_id' => $berlin->id,
                'precision' => 'neighborhood',
            ],
        ]);

        Queue::assertPushed(UpdateUserDiscoveryCache::class, 1);
    });

    it('leaves a member without an area alone: nothing is written, logged or dispatched', function () {
        $member = User::factory()->create();
        Queue::fake();

        DB::enableQueryLog();
        app(HomeAreaService::class)->clear($member);
        $writes = homeAreaWritesToUsers(DB::getQueryLog());
        DB::disableQueryLog();

        expect($writes)->toBe([])
            ->and(homeAreaStored($member))->toBe(homeAreaEmptyColumns())
            ->and($this->logRecord('home_area.cleared'))->toBeNull();
        Queue::assertNothingPushed();
    });
});

describe('what a change triggers', function () {
    it('dispatches the discovery cache refresh for every change', function () {
        $berlin = homeAreaBerlin();
        $toHub = User::factory()->create();
        $toNeighborhood = User::factory()->create();
        $cleared = User::factory()->withHomeArea($berlin)->create();
        homeAreaFakeReverseLookups(homeAreaCityBody('Berlin', 62422, 'Q64', '52.5173885', '13.3951309'), null);
        Queue::fake();

        $service = app(HomeAreaService::class);
        $service->setHub($toHub, $berlin, 'declared');
        $service->setNeighborhood($toNeighborhood, $berlin, 'u33dc', 'declared');
        $service->clear($cleared);

        Queue::assertPushed(UpdateUserDiscoveryCache::class, 3);

        foreach ([$toHub, $toNeighborhood, $cleared] as $member) {
            Queue::assertPushedOn('discovery', UpdateUserDiscoveryCache::class, fn (UpdateUserDiscoveryCache $job): bool => $job->userId === $member->id && $job->triggerType === 'location_change');
        }
    });

    it('triggers nothing when a member re-confirms the hub they already hold', function () {
        $berlin = homeAreaBerlin();
        $member = User::factory()->withHomeArea($berlin)->create();
        $opportunities = DashboardSection::Opportunities;

        // Everything a change of position would invalidate, cached beforehand.
        Cache::put($opportunities->trackingKey($member->id), [$opportunities->readKey($member->id, 'u33d')], 600);
        Cache::put($opportunities->readKey($member->id, 'u33d'), ['games' => []], 600);
        Cache::put('dashboard:trending:u33d', ['games' => []], 600);
        app(CityDirectoryService::class)->resolveStatus('berlin');

        $this->travel(1)->minutes();
        Queue::fake();

        // The dashboard re-ask or the profile editor, answered with the same hub.
        app(HomeAreaService::class)->setHub($member, $berlin, 'declared');

        // Not a change of position (R022): no refresh job, nothing invalidated.
        Queue::assertNothingPushed();
        expect(Cache::has($opportunities->readKey($member->id, 'u33d')))->toBeTrue()
            ->and(Cache::has('dashboard:trending:u33d'))->toBeTrue()
            ->and(Cache::has('city-hubs:summary:berlin'))->toBeTrue()
            // The row is still written and logged: the choice is the member's own now.
            ->and($member->fresh()->home_source)->toBe('declared')
            ->and($member->fresh()->home_set_at->toDateTimeString())->toBe(now()->toDateTimeString())
            ->and($this->logRecord('home_area.set'))->not->toBeNull();
    });

    it('triggers nothing when a member re-confirms the neighborhood cell they already hold', function () {
        $berlin = homeAreaBerlin();
        homeAreaFakeReverseLookups(
            homeAreaCityBody('Berlin', 62422, 'Q64', '52.5173885', '13.3951309'),
            homeAreaDistrictBody('Friedrichshain-Kreuzberg'),
        );
        $member = User::factory()->withHomeArea($berlin, 'u33d9')->create();
        $opportunities = DashboardSection::Opportunities;
        Cache::put($opportunities->trackingKey($member->id), [$opportunities->readKey($member->id, 'u33d')], 600);
        Cache::put($opportunities->readKey($member->id, 'u33d'), ['games' => []], 600);
        Queue::fake();

        app(HomeAreaService::class)->setNeighborhood($member, $berlin, 'u33d9', 'browser');

        Queue::assertNothingPushed();
        expect(Cache::has($opportunities->readKey($member->id, 'u33d')))->toBeTrue()
            // The row is still written: the fixture leaves the district and the
            // source null, and this write fills both.
            ->and($member->fresh()->home_district)->toBe('Friedrichshain-Kreuzberg')
            ->and($member->fresh()->home_source)->toBe('browser');
    });

    it('still triggers when a member refines to a neighborhood inside the same tile', function () {
        $berlin = homeAreaBerlin();
        homeAreaFakeReverseLookups(
            homeAreaCityBody('Berlin', 62422, 'Q64', '52.5173885', '13.3951309'),
            homeAreaDistrictBody('Friedrichshain-Kreuzberg'),
        );
        $member = User::factory()->withHomeArea($berlin)->create();
        $opportunities = DashboardSection::Opportunities;
        Cache::put($opportunities->trackingKey($member->id), [$opportunities->readKey($member->id, 'u33d')], 600);
        Cache::put($opportunities->readKey($member->id, 'u33d'), ['games' => []], 600);
        Queue::fake();

        app(HomeAreaService::class)->setNeighborhood($member, $berlin, 'u33d9', 'browser');

        // Same tile, but not the same position: the member's point moved to
        // the cell's centre, so what was cached for them is stale. A tile-only
        // comparison would wrongly silence this.
        expect($member->fresh()->home_geohash_4)->toBe('u33d');
        Queue::assertPushed(UpdateUserDiscoveryCache::class, 1);
        expect(Cache::missing($opportunities->readKey($member->id, 'u33d')))->toBeTrue();
    });

    it("invalidates the member's opportunities and the trending cache of the tile they leave and of the tile they join", function () {
        $berlin = homeAreaBerlin();
        // On the hub, the member is placed at its centroid: tile u33d. Spandau
        // lies in tile u336 — refining to it moves them between tiles.
        $member = User::factory()->withHomeArea($berlin)->create();
        homeAreaFakeReverseLookups(homeAreaCityBody('Berlin', 62422, 'Q64', '52.5173885', '13.3951309'), homeAreaDistrictBody('Spandau'));

        // What the dashboard holds for the member in their tile, and for
        // the tiles around them — the shape DashboardCacheService stores.
        $opportunities = DashboardSection::Opportunities;
        Cache::put($opportunities->trackingKey($member->id), [$opportunities->readKey($member->id, 'u33d')], 600);
        Cache::put($opportunities->readKey($member->id, 'u33d'), ['games' => []], 600);
        Cache::put('dashboard:trending:u33d', ['games' => []], 600);
        Cache::put('dashboard:trending:u336', ['games' => []], 600);
        Cache::put('dashboard:trending:u281', ['games' => []], 600);

        app(HomeAreaService::class)->setNeighborhood($member, $berlin, 'u336u', 'declared');

        expect(Cache::missing($opportunities->readKey($member->id, 'u33d')))->toBeTrue()
            ->and(Cache::missing('dashboard:trending:u33d'))->toBeTrue()
            ->and(Cache::missing('dashboard:trending:u336'))->toBeTrue()
            // A tile the member was never in is not touched.
            ->and(Cache::has('dashboard:trending:u281'))->toBeTrue();
    });

    it('forgets the cached resolution of the hub the member leaves and of the hub they join', function () {
        $munich = homeAreaMunich();
        $berlin = homeAreaBerlin();
        $member = User::factory()->withHomeArea($munich)->create();
        $directory = app(CityDirectoryService::class);

        // Both hubs resolved once — an answer is cached whether or not the hub qualifies.
        $directory->resolveStatus('munich');
        $directory->resolveStatus('berlin');

        expect(Cache::has('city-hubs:summary:munich'))->toBeTrue()
            ->and(Cache::has('city-hubs:summary:berlin'))->toBeTrue();

        app(HomeAreaService::class)->setHub($member, $berlin, 'declared');

        expect(Cache::missing('city-hubs:summary:munich'))->toBeTrue()
            ->and(Cache::missing('city-hubs:summary:berlin'))->toBeTrue();

        // Clearing forgets the hub they were on, and only that one.
        $directory->resolveStatus('berlin');
        $directory->resolveStatus('munich');

        app(HomeAreaService::class)->clear($member);

        expect(Cache::missing('city-hubs:summary:berlin'))->toBeTrue()
            ->and(Cache::has('city-hubs:summary:munich'))->toBeTrue();
    });

    it("shows a member's move on the next resolution of both hubs", function () {
        $munich = homeAreaMunich();
        $berlin = homeAreaBerlin();

        // A hub resolves only through its linked locations: one per hub.
        Location::factory()->inCity($munich)->create(['latitude' => 48.1375, 'longitude' => 11.575]);
        Location::factory()->inCity($berlin)->create(['latitude' => 52.5173885, 'longitude' => 13.3951309]);

        $member = User::factory()->withHomeArea($munich)->create();
        $directory = app(CityDirectoryService::class);

        // Both hubs resolved once — the member is on Munich, nobody on Berlin.
        expect($directory->resolveCity('munich')->membersCount)->toBe(1)
            ->and($directory->resolveCity('berlin')->membersCount)->toBe(0);

        app(HomeAreaService::class)->setHub($member, $berlin, 'declared');

        // The next resolution of each hub sees the move: the write forgot
        // both cached resolutions, so neither can keep the old number.
        expect($directory->resolveCity('munich')->membersCount)->toBe(0)
            ->and($directory->resolveCity('berlin')->membersCount)->toBe(1);

        // Clearing the area shows on the hub the member was on.
        app(HomeAreaService::class)->clear($member);

        expect($directory->resolveCity('berlin')->membersCount)->toBe(0);
    });
});

describe('refreshHubPrecision', function () {
    it('fills the derived columns of the hub members once the city has a centroid, in one update, and leaves a neighborhood member alone', function () {
        $berlin = homeAreaLegacyCity('berlin', 'Berlin');
        $munich = homeAreaMunich();
        $hubMembers = User::factory()->count(2)->withHomeArea($berlin)->create();
        $neighborhoodMember = User::factory()->withHomeArea($berlin, 'u33d9')->create();
        $munichMember = User::factory()->withHomeArea($munich)->create();
        $neighborhoodBefore = homeAreaStored($neighborhoodMember);
        $munichBefore = homeAreaStored($munichMember);

        // The rebuild adopts the row: it gains a centroid in the database.
        // The instance in hand still does not know.
        $berlin->forceFill(['latitude' => 52.5173885, 'longitude' => 13.3951309, 'geohash_4' => 'u33d', 'region_prefix' => 'u33'])->save();

        DB::enableQueryLog();
        $refreshed = app(HomeAreaService::class)->refreshHubPrecision($berlin);
        $writes = homeAreaWritesToUsers(DB::getQueryLog());
        DB::disableQueryLog();

        expect($refreshed)->toBe(2)
            ->and($writes)->toHaveCount(1);

        foreach ($hubMembers as $member) {
            expect(Arr::except(homeAreaStored($member), ['home_set_at']))->toBe(homeAreaHubColumns($berlin, null));
        }

        // A cell does not depend on the centroid, and neither does another city's member.
        expect(homeAreaStored($neighborhoodMember))->toBe($neighborhoodBefore)
            ->and(homeAreaStored($munichMember))->toBe($munichBefore);

        expect($this->logRecord('home_area.hub_refreshed'))->toBe([
            'message' => 'home_area.hub_refreshed',
            'level_name' => 'INFO',
            'context' => ['city_id' => $berlin->id, 'members' => 2],
        ]);
    });

    it('counts a city without hub members as none, and writes no update when it has no centroid to place them at', function () {
        // A neighborhood member on a hub that still has no centroid: nothing to derive, nothing touched.
        $legacy = homeAreaLegacyCity('berlin', 'Berlin');
        $member = User::factory()->withHomeArea($legacy, 'u33d9')->create();
        $before = homeAreaStored($member);

        expect(app(HomeAreaService::class)->refreshHubPrecision($legacy))->toBe(0)
            ->and(homeAreaStored($member))->toBe($before);
    });
});

describe('the factory state', function () {
    it('stores a hub exactly as the service does for the same city', function () {
        $berlin = homeAreaBerlin();
        $fromFactory = User::factory()->withHomeArea($berlin)->create();
        $fromService = User::factory()->create();
        Queue::fake();

        app(HomeAreaService::class)->setHub($fromService, $berlin, 'declared');

        // The fixture names no source; everything else is the service's row.
        expect(Arr::except(homeAreaStored($fromFactory), ['home_source', 'home_set_at']))
            ->toBe(Arr::except(homeAreaStored($fromService), ['home_source', 'home_set_at']));
        Http::assertNothingSent();
    });

    it('stores a neighborhood exactly as the service does for the same city and cell', function () {
        $berlin = homeAreaBerlin();
        $fromFactory = User::factory()->withHomeArea($berlin, 'u33dc')->create();
        $fromService = User::factory()->create();
        homeAreaFakeReverseLookups(homeAreaCityBody('Berlin', 62422, 'Q64', '52.5173885', '13.3951309'), null);
        Queue::fake();

        app(HomeAreaService::class)->setNeighborhood($fromService, $berlin, 'u33dc', 'declared');

        expect(Arr::except(homeAreaStored($fromFactory), ['home_source', 'home_set_at']))
            ->toBe(Arr::except(homeAreaStored($fromService), ['home_source', 'home_set_at']));
    });

    it('places a member nowhere on a hub that carries no centroid', function () {
        $legacy = homeAreaLegacyCity('berlin', 'Berlin');
        homeAreaFakeRefusesEveryRequest();

        $member = User::factory()->withHomeArea($legacy)->create();

        expect(Arr::except(homeAreaStored($member), ['home_set_at']))->toBe([
            'home_city_id' => $legacy->id,
            'home_precision' => 'hub',
            'home_latitude' => null,
            'home_longitude' => null,
            'home_geohash_4' => null,
            'home_geohash_5' => null,
            'home_district' => null,
            'home_source' => null,
        ]);
        Http::assertNothingSent();
    });

    it('refuses a missing hub and a cell that is not five characters', function () {
        $berlin = homeAreaBerlin();

        expect(fn () => User::factory()->withHomeArea()->create())
            ->toThrow(InvalidArgumentException::class)
            ->and(fn () => User::factory()->withHomeArea($berlin, 'u33d')->create())
            ->toThrow(InvalidArgumentException::class, '5-character')
            ->and(fn () => User::factory()->withHomeArea($berlin, 'U33DC')->create())
            ->toThrow(InvalidArgumentException::class);

        expect(User::count())->toBe(0);
    });
});

describe('a hub that goes away', function () {
    it('takes the member off it without deleting the member', function () {
        $berlin = homeAreaBerlin();
        $member = User::factory()->withHomeArea($berlin, 'u33d9')->create();

        $berlin->delete();

        expect(User::query()->whereKey($member->id)->exists())->toBeTrue()
            ->and($member->fresh()->home_city_id)->toBeNull()
            ->and($member->fresh()->hasHomeArea())->toBeFalse()
            ->and($member->fresh()->homeArea())->toBeNull();
    });
});

describe('what is refused', function () {
    it('refuses a source it does not know, before anything is written', function () {
        $berlin = homeAreaBerlin();
        $member = User::factory()->create();
        homeAreaFakeRefusesEveryRequest();
        Queue::fake();

        expect(fn () => app(HomeAreaService::class)->setHub($member, $berlin, 'telepathy'))
            ->toThrow(InvalidArgumentException::class, 'source of a home area')
            ->and(fn () => app(HomeAreaService::class)->setNeighborhood($member, $berlin, 'u33d9', 'telepathy'))
            ->toThrow(InvalidArgumentException::class, 'source of a home area');

        expect(homeAreaStored($member))->toBe(homeAreaEmptyColumns())
            ->and($this->logRecord('home_area.set'))->toBeNull();
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    });

    it('refuses a member or a hub that was never saved', function () {
        $berlin = homeAreaBerlin();
        $member = User::factory()->create();

        expect(fn () => app(HomeAreaService::class)->setHub(User::factory()->make(), $berlin, 'declared'))
            ->toThrow(InvalidArgumentException::class, 'saved member')
            ->and(fn () => app(HomeAreaService::class)->setNeighborhood($member, City::factory()->make(), 'u33d9', 'declared'))
            ->toThrow(InvalidArgumentException::class, 'saved city')
            ->and(fn () => app(HomeAreaService::class)->clear(User::factory()->make()))
            ->toThrow(InvalidArgumentException::class, 'saved member');

        expect(homeAreaStored($member))->toBe(homeAreaEmptyColumns());
    });

    it('refuses to write a member whose row is gone', function () {
        $berlin = homeAreaBerlin();
        $member = User::factory()->create();

        // The instance still believes it exists.
        User::query()->whereKey($member->id)->delete();
        Queue::fake();

        expect(fn () => app(HomeAreaService::class)->setHub($member, $berlin, 'declared'))
            ->toThrow(UnexpectedValueException::class);

        expect(User::query()->whereKey($member->id)->exists())->toBeFalse()
            ->and($this->logRecord('home_area.set'))->toBeNull();
        Queue::assertNothingPushed();
    });
});
