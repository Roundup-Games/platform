<?php

use App\Exceptions\CityIdentityConflict;
use App\Models\City;
use App\Models\CityAlias;
use App\Models\CityCell;
use App\Models\Location;
use App\Models\User;
use App\Services\CityRegistryService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Traits\CapturesLogRecords;

uses(CapturesLogRecords::class);

//
// cityhubs:rebuild-canonical (D359, M086 / S02-T04): the one-time rebuild
// of the registry around canonical identities. The registry used to be
// keyed on typed text plus a geohash region, so one city became several
// hubs — production held 14 rows of which 9 stood for 4 cities, several
// with the wrong country (.gsd/research/locations-and-onboarding-2026-11
// 07, Q4c and Q12). The command groups rows by the key of their name, asks
// the geocoder once per group, keeps the bare-slug row and collapses the
// suffixed duplicates into it through CityMergeService.
//
// Helpers carry a rebuild- prefix: sibling Console tests share the global
// namespace.
//
// One Http::fake callback per test: callbacks stack, a second one never
// replaces the first (KNOWLEDGE L417).
//
// Geohashes are pinned literals (Geohash::tilePrefix at authoring time):
//   Vienna  centroid 48.2084900/16.3731200 -> u2ed (region u2e)
//   Hamburg centroid 53.5587900/9.7777000 -> u1wb (region u1w)
//   Munich  centroid 48.1375000/11.5750000 -> u281 (region u28)
//   Berlin  centroid 52.5173885/13.3951309 -> u33d (region u33)
//
// Hub-fixture serialization: see serializeCityRegistryWrites() in tests/Pest.php.
// The seed holds nine fixed registry rows in one transaction — hamburg
// before berlin, the order its Console sibling RecomputeCityHubsTest
// reverses — plus two fixed cells and pinned OSM ids.
beforeEach(function () {
    serializeCityRegistryWrites();
    Cache::flush();
    $this->captureLogRecords();
});

/**
 * One city-level Nominatim /search result — the body searchCities() reads.
 */
function rebuildSearchResult(string $name, string $countryCode, int $osmId, string $wikidata, string $lat, string $lon): array
{
    return [[
        'osm_type' => 'relation',
        'osm_id' => $osmId,
        'lat' => $lat,
        'lon' => $lon,
        'name' => $name,
        'display_name' => $name,
        'address' => ['city' => $name, 'country_code' => $countryCode],
        'addresstype' => 'city',
        'category' => 'boundary',
        'type' => 'administrative',
        'extratags' => ['wikidata' => $wikidata],
    ]];
}

function rebuildViennaResult(): array
{
    return rebuildSearchResult('Vienna', 'at', 61568, 'Q1741', '48.2084900', '16.3731200');
}

/**
 * The Vienna lookup as the registry takes it: one element of what
 * GeocodingService::searchCities() returns — country already alpha-3,
 * OSM type spelled out, the class and centroid under the registry's keys.
 */
function rebuildViennaLookup(array $overrides = []): array
{
    return array_merge([
        'osm_type' => 'relation',
        'osm_id' => 61568,
        'osm_class' => 'boundary',
        'wikidata_id' => 'Q1741',
        'name' => 'Vienna',
        'country_code' => 'AUT',
        'latitude' => 48.20849,
        'longitude' => 16.37312,
    ], $overrides);
}

/**
 * What Nominatim answers for every name of the production-shaped seed.
 * Nothing in DEU, AUT or CHE is called "Green, OH": an empty result.
 *
 * @return array<string, list<array<string, mixed>>>
 */
function rebuildSearchAnswers(): array
{
    return [
        'Vienna' => rebuildViennaResult(),
        'Hamburg' => rebuildSearchResult('Hamburg', 'de', 62782, 'Q1055', '53.5587900', '9.7777000'),
        'Munich' => rebuildSearchResult('Munich', 'de', 62578, 'Q1726', '48.1375000', '11.5750000'),
        'Berlin' => rebuildSearchResult('Berlin', 'de', 62422, 'Q64', '52.5173885', '13.3951309'),
        'Green, OH' => [],
    ];
}

/**
 * Answer each city-name search with its Nominatim body and throw on any
 * other request — another endpoint, a name that was not planned, or the
 * countries in another form than the alpha-2 list the service sends — so an
 * unexpected call fails the test.
 *
 * @param  array<string, list<array<string, mixed>>>  $answers  by the searched name
 */
function rebuildFakeCitySearch(array $answers): void
{
    // No return type: Http::response() answers with a promise.
    Http::fake(function (HttpRequest $request) use ($answers) {
        $url = $request->url();
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $name = $query['q'] ?? null;

        if (str_ends_with((string) parse_url($url, PHP_URL_PATH), '/search')
            && is_string($name)
            && array_key_exists($name, $answers)
            && ($query['countrycodes'] ?? null) === 'de,at,ch') {
            return Http::response($answers[$name], 200);
        }

        throw new RuntimeException('Unexpected request while rebuilding the registry: '.$request->method().' '.$request->uri());
    });
}

/**
 * The names searched so far, in order.
 *
 * @return list<string>
 */
function rebuildSearchedNames(): array
{
    return Http::recorded()
        ->map(function (array $pair): string {
            parse_str((string) parse_url($pair[0]->url(), PHP_URL_QUERY), $query);

            return (string) ($query['q'] ?? '');
        })
        ->values()
        ->all();
}

/**
 * A legacy registry row the way production holds it: a typed name, the
 * region of whatever coordinates it was keyed on, no identity.
 *
 * @param  array<string, mixed>  $attributes
 */
function rebuildLegacyRow(string $slug, string $city, ?string $country, ?string $regionPrefix, ?Carbon $createdAt = null, array $attributes = []): City
{
    return City::factory()->create(array_merge([
        'slug' => $slug,
        'city' => $city,
        'country' => $country,
        'region_prefix' => $regionPrefix,
        'created_at' => $createdAt ?? now()->subDays(40),
    ], $attributes));
}

/**
 * A registry shaped like production's, each row with one linked location:
 * Vienna in three rows (the bare slug with the wrong country, and the
 * NEWEST of the three), Hamburg and Munich in two each, curated and
 * featured Berlin alone, and the "Green, OH" test row.
 *
 * @return array<string, City> by slug
 */
function rebuildSeedRegistry(): array
{
    $now = now();

    /** @var array<string, City> $rows */
    $rows = [
        'vienna' => rebuildLegacyRow('vienna', 'Vienna', 'DEU', 'u33', $now->copy()->subDays(10)),
        'vienna-u28' => rebuildLegacyRow('vienna-u28', 'Vienna', 'CHE', 'u28', $now->copy()->subDays(30)),
        'vienna-u2e' => rebuildLegacyRow('vienna-u2e', 'Vienna', 'AUT', 'u2e', $now->copy()->subDays(20)),
        'hamburg' => rebuildLegacyRow('hamburg', 'Hamburg', 'DEU', 'u33', $now->copy()->subDays(25)),
        'hamburg-u1x' => rebuildLegacyRow('hamburg-u1x', 'Hamburg', 'DEU', 'u1x', $now->copy()->subDays(5)),
        'munich' => rebuildLegacyRow('munich', 'Munich', 'DEU', 'u28', $now->copy()->subDays(25)),
        'munich-u33' => rebuildLegacyRow('munich-u33', 'Munich', 'AUT', 'u33', $now->copy()->subDays(5)),
        // Berlin stays curated and featured (D359). Both are written with the
        // row: the saving hook promotes a row on a curation touch, but only
        // once the instance carries curation_state — a DB default it does
        // not have right after create().
        'berlin' => rebuildLegacyRow('berlin', 'Berlin', 'DEU', 'u33', $now->copy()->subDays(60), ['featured' => true, 'curation_state' => 'curated']),
        'green-oh' => rebuildLegacyRow('green-oh', 'Green, OH', 'USA', null, $now->copy()->subDays(1)),
    ];

    foreach ($rows as $row) {
        Location::factory()->inCity($row)->create();
    }

    return $rows;
}

/** The survivor of each merged row of the seed: merged slug => surviving slug. */
function rebuildMergePlan(): array
{
    return [
        'vienna-u28' => 'vienna',
        'vienna-u2e' => 'vienna',
        'hamburg-u1x' => 'hamburg',
        'munich-u33' => 'munich',
    ];
}

/**
 * A member's home-area columns exactly as the row holds them — raw
 * database values, no cast applied.
 *
 * @return array<string, string|null>
 */
function rebuildHomeColumns(User $member): array
{
    $row = $member->fresh() ?? throw new RuntimeException('The member row is gone.');

    return array_merge(
        array_fill_keys([
            'home_city_id', 'home_precision', 'home_latitude', 'home_longitude',
            'home_geohash_4', 'home_geohash_5', 'home_district', 'home_source', 'home_set_at',
        ], null),
        Arr::only($row->getAttributes(), [
            'home_city_id', 'home_precision', 'home_latitude', 'home_longitude',
            'home_geohash_4', 'home_geohash_5', 'home_district', 'home_source', 'home_set_at',
        ]),
    );
}

describe('cityhubs:rebuild-canonical', function () {
    it('prints a real plan in a dry run, and changes nothing', function () {
        $rows = rebuildSeedRegistry();
        rebuildFakeCitySearch(rebuildSearchAnswers());

        $this->artisan('cityhubs:rebuild-canonical', ['--dry-run' => true])
            ->assertSuccessful()
            ->expectsOutputToContain('Dry run: every group is looked up, nothing is written.')
            ->expectsOutputToContain('adopt       berlin: Berlin, DEU, R62422')
            ->expectsOutputToContain('unresolved  green-oh (Green, OH): no city-level result, left untouched')
            ->expectsOutputToContain('merge       hamburg <- hamburg-u1x: Hamburg, DEU, R62782')
            ->expectsOutputToContain('merge       munich <- munich-u33: Munich, DEU, R62578')
            ->expectsOutputToContain('merge       vienna <- vienna-u28, vienna-u2e: Vienna, AUT, R61568')
            ->expectsOutputToContain('5 group(s): 3 merged (4 row(s) collapsed), 1 adopted, 0 already canonical, 1 unresolved, 0 conflict(s). Dry run: nothing was written.');

        // The plan is real: exactly one lookup per group, by the name of
        // the row that survives, restricted to the served countries.
        expect(rebuildSearchedNames())->toBe(['Berlin', 'Green, OH', 'Hamburg', 'Munich', 'Vienna']);
        Http::assertSentCount(5);

        // And nothing was written.
        expect(City::count())->toBe(9)
            ->and(City::query()->whereNull('osm_id')->count())->toBe(9)
            ->and($rows['vienna']->fresh()->country)->toBe('DEU')
            ->and($rows['vienna']->fresh()->region_prefix)->toBe('u33')
            ->and(CityAlias::count())->toBe(0)
            ->and(Location::query()->where('city_id', $rows['vienna-u28']->id)->count())->toBe(1)
            ->and($this->logRecord('cityhub.rebuild')['context']['dry_run'])->toBeTrue();
    });

    it('keeps the bare slug — though its country was wrong and it was the newest row — with the candidate\'s country and identity', function () {
        $rows = rebuildSeedRegistry();
        rebuildFakeCitySearch(rebuildSearchAnswers());

        $this->artisan('cityhubs:rebuild-canonical')
            ->assertSuccessful()
            ->expectsOutputToContain('5 group(s): 3 merged (4 row(s) collapsed), 1 adopted, 0 already canonical, 1 unresolved, 0 conflict(s).');

        $vienna = City::query()->where('slug', 'vienna')->firstOrFail();

        expect($vienna->id)->toBe($rows['vienna']->id)
            ->and($vienna->city)->toBe('Vienna')
            ->and($vienna->country)->toBe('AUT')
            ->and($vienna->osm_type)->toBe('R')
            ->and($vienna->osm_id)->toBe(61568)
            ->and($vienna->osm_class)->toBe('boundary')
            ->and($vienna->wikidata_id)->toBe('Q1741')
            ->and($vienna->latitude)->toBe('48.2084900')
            ->and($vienna->longitude)->toBe('16.3731200')
            ->and($vienna->geohash_4)->toBe('u2ed')
            ->and($vienna->region_prefix)->toBe('u2e');

        // One row per city, under its bare slug, with the candidate's country.
        expect(City::query()->orderBy('slug')->pluck('country', 'slug')->all())->toBe([
            'berlin' => 'DEU',
            'green-oh' => 'USA',
            'hamburg' => 'DEU',
            'munich' => 'DEU',
            'vienna' => 'AUT',
        ])->and(City::query()->whereNotNull('osm_id')->count())->toBe(4);

        // Curation is not identity: Berlin stays curated and featured.
        $berlin = City::query()->where('slug', 'berlin')->firstOrFail();

        expect($berlin->id)->toBe($rows['berlin']->id)
            ->and($berlin->featured)->toBeTrue()
            ->and($berlin->curation_state)->toBe('curated')
            ->and($berlin->osm_id)->toBe(62422)
            ->and($berlin->geohash_4)->toBe('u33d');
    });

    it('re-points the locations, records every merged slug as an alias, and moves the cell cache to the survivor', function () {
        $rows = rebuildSeedRegistry();
        rebuildFakeCitySearch(rebuildSearchAnswers());

        // Cells the registry cached before the rebuild — one for a row that
        // is about to be merged, one for a survivor.
        CityCell::query()->create(['geohash' => 'u2edn', 'city_id' => $rows['vienna-u2e']->id]);
        CityCell::query()->create(['geohash' => 'u281z', 'city_id' => $rows['munich']->id]);

        $this->artisan('cityhubs:rebuild-canonical')->assertSuccessful();

        foreach (rebuildMergePlan() as $merged => $survivor) {
            expect(Location::query()->where('city_id', $rows[$merged]->id)->count())->toBe(0)
                ->and(Location::query()->where('city_id', $rows[$survivor]->id)->count())->toBeGreaterThan(0);

            $alias = CityAlias::query()
                ->where('city_id', $rows[$survivor]->id)
                ->where('alias', $merged)
                ->where('normalized_key', $merged)
                ->where('source', 'merge')
                ->first();

            expect($alias)->not->toBeNull();
        }

        // Every location is still linked, now to one of the survivors.
        expect(Location::query()->count())->toBe(9)
            ->and(Location::query()->whereNull('city_id')->count())->toBe(0)
            ->and($rows['vienna']->fresh()->locations()->count())->toBe(3)
            ->and($rows['hamburg']->fresh()->locations()->count())->toBe(2)
            ->and($rows['munich']->fresh()->locations()->count())->toBe(2)
            ->and(CityAlias::count())->toBe(4);

        expect(CityCell::query()->find('u2edn')->city_id)->toBe($rows['vienna']->id)
            ->and(CityCell::query()->find('u281z')->city_id)->toBe($rows['munich']->id)
            ->and(CityCell::count())->toBe(2);
    });

    it('merges nothing on a second run and asks only for the name that is still unresolved', function () {
        $rows = rebuildSeedRegistry();
        rebuildFakeCitySearch(rebuildSearchAnswers());

        $this->artisan('cityhubs:rebuild-canonical')->assertSuccessful();

        expect(rebuildSearchedNames())->toBe(['Berlin', 'Green, OH', 'Hamburg', 'Munich', 'Vienna']);

        // The geocoder keeps a negative answer for five minutes. Flush it,
        // so the second run is observed asking — not being answered from a
        // cache the command does not own.
        Cache::flush();

        $this->artisan('cityhubs:rebuild-canonical')
            ->assertSuccessful()
            ->expectsOutputToContain('canonical   berlin')
            ->expectsOutputToContain('canonical   hamburg')
            ->expectsOutputToContain('canonical   munich')
            ->expectsOutputToContain('canonical   vienna')
            ->expectsOutputToContain('unresolved  green-oh (Green, OH): no city-level result, left untouched')
            ->expectsOutputToContain('5 group(s): 0 merged (0 row(s) collapsed), 0 adopted, 4 already canonical, 1 unresolved, 0 conflict(s).');

        // One request in the second run — for the unresolved name, none for a resolved city.
        expect(rebuildSearchedNames())->toBe(['Berlin', 'Green, OH', 'Hamburg', 'Munich', 'Vienna', 'Green, OH']);
        Http::assertSentCount(6);

        // Nothing merged again; the unresolved row remains as it was.
        expect(City::count())->toBe(5)
            ->and(CityAlias::count())->toBe(4)
            ->and($rows['green-oh']->fresh()->hasCanonicalIdentity())->toBeFalse()
            ->and($rows['green-oh']->fresh()->country)->toBe('USA')
            ->and(Location::query()->where('city_id', $rows['green-oh']->id)->count())->toBe(1);
    });

    it('logs cityhub.rebuild with the counts of the run', function () {
        rebuildSeedRegistry();
        rebuildFakeCitySearch(rebuildSearchAnswers());

        $this->artisan('cityhubs:rebuild-canonical', ['--dry-run' => true])->assertSuccessful();
        $this->artisan('cityhubs:rebuild-canonical')->assertSuccessful();

        $records = array_values(array_filter($this->logRecords(), fn (array $record): bool => $record['message'] === 'cityhub.rebuild'));

        expect($records)->toHaveCount(2)
            ->and($records[0]['level_name'])->toBe('INFO')
            ->and(Arr::except($records[0]['context'], ['duration_ms']))->toBe([
                'groups' => 5,
                'merged' => 3,
                'merged_rows' => 4,
                'adopted' => 1,
                'canonical' => 0,
                'unresolved' => 1,
                'conflict' => 0,
                'dry_run' => true,
            ]);

        // The counts are per run: a command instance outlives one run.
        expect(Arr::except($records[1]['context'], ['duration_ms']))->toBe([
            'groups' => 5,
            'merged' => 3,
            'merged_rows' => 4,
            'adopted' => 1,
            'canonical' => 0,
            'unresolved' => 1,
            'conflict' => 0,
            'dry_run' => false,
        ])->and($records[1]['context']['duration_ms'])->toBeInt();
    });

    it('keeps the oldest row of a group that has no bare slug', function () {
        // München keyed as "munchen" (CityNormalizer folds ue): neither
        // slug is that key — SlugService expands ü to ue — so the oldest row survives.
        $muenchen = rebuildLegacyRow('muenchen', 'München', 'DEU', 'u28', now()->subDays(30));
        rebuildLegacyRow('munchen-u28', 'Muenchen', 'DEU', 'u28', now()->subDays(5));
        rebuildFakeCitySearch(['München' => rebuildSearchResult('München', 'de', 62578, 'Q1726', '48.1375000', '11.5750000')]);

        $this->artisan('cityhubs:rebuild-canonical')
            ->assertSuccessful()
            ->expectsOutputToContain('merge       munchen <- munchen-u28: München, DEU, R62578');

        expect(City::count())->toBe(1)
            ->and(City::query()->whereKey($muenchen->id)->value('osm_id'))->toBe(62578)
            ->and(CityAlias::query()->where('city_id', $muenchen->id)->where('alias', 'munchen-u28')->exists())->toBeTrue();
    });

    it("gives a hub's members the columns of the centroid it gains, and moves a merged hub's members to the survivor", function () {
        // Members put on two legacy rows before the rebuild — the production
        // order (the cut-over backfills, then the operator rebuilds):
        // neither row has a centroid, so the hub members are placed nowhere.
        $berlin = rebuildLegacyRow('berlin', 'Berlin', 'DEU', 'u33');
        $hamburg = rebuildLegacyRow('hamburg', 'Hamburg', 'DEU', 'u1x');
        $hamburgSuffixed = rebuildLegacyRow('hamburg-u1x', 'Hamburg', 'DEU', 'u1x', now()->subDays(5));
        $berlinMember = User::factory()->withHomeArea($berlin)->create();
        $mergedMember = User::factory()->withHomeArea($hamburgSuffixed)->create();
        $neighborhoodMember = User::factory()->withHomeArea($hamburgSuffixed, 'u1wbw')->create();
        $neighborhoodBefore = rebuildHomeColumns($neighborhoodMember);
        rebuildFakeCitySearch(rebuildSearchAnswers());

        // A dry run writes nothing.
        $this->artisan('cityhubs:rebuild-canonical', ['--dry-run' => true])->assertSuccessful();

        expect(rebuildHomeColumns($berlinMember)['home_latitude'])->toBeNull()
            ->and(rebuildHomeColumns($mergedMember)['home_city_id'])->toBe($hamburgSuffixed->id);

        $this->artisan('cityhubs:rebuild-canonical')->assertSuccessful();

        // The adopted row gained its centroid, and its hub member the columns derived from it.
        expect(Arr::except(rebuildHomeColumns($berlinMember), ['home_set_at']))->toBe([
            'home_city_id' => $berlin->id,
            'home_precision' => 'hub',
            'home_latitude' => '52.5173885',
            'home_longitude' => '13.3951309',
            'home_geohash_4' => 'u33d',
            'home_geohash_5' => 'u33db',
            'home_district' => null,
            'home_source' => null,
        ]);

        // The merged row's hub member followed it to the survivor, and gained the survivor's centroid.
        expect(Arr::except(rebuildHomeColumns($mergedMember), ['home_set_at']))->toBe([
            'home_city_id' => $hamburg->id,
            'home_precision' => 'hub',
            'home_latitude' => '53.5587900',
            'home_longitude' => '9.7777000',
            'home_geohash_4' => 'u1wb',
            'home_geohash_5' => 'u1wbw',
            'home_district' => null,
            'home_source' => null,
        ]);

        // Its neighborhood member followed too, and kept the cell.
        expect(rebuildHomeColumns($neighborhoodMember))
            ->toBe(['home_city_id' => $hamburg->id] + Arr::except($neighborhoodBefore, ['home_city_id']));
    });

    it("collapses the group's own canonical row into the bare slug, which takes over its identity", function () {
        // Between the deploy and the rebuild an admin linked a hub from
        // coordinates: the registry could not claim `vienna` (wrong
        // country) and created `vienna-61568` instead.
        $vienna = rebuildLegacyRow('vienna', 'Vienna', 'DEU', 'u33');
        $created = City::factory()->canonical([
            'slug' => 'vienna-61568',
            'city' => 'Vienna',
            'country' => 'AUT',
            'osm_type' => 'R',
            'osm_id' => 61568,
            'osm_class' => 'boundary',
            'wikidata_id' => 'Q1741',
        ])->create();
        Location::factory()->inCity($vienna)->create();
        Location::factory()->inCity($created)->create();
        rebuildFakeCitySearch(['Vienna' => rebuildViennaResult()]);

        $this->artisan('cityhubs:rebuild-canonical')
            ->assertSuccessful()
            ->expectsOutputToContain('merge       vienna <- vienna-61568: Vienna, AUT, R61568');

        expect(City::count())->toBe(1)
            ->and(City::query()->where('slug', 'vienna')->firstOrFail()->osm_id)->toBe(61568)
            ->and($vienna->fresh()->locations()->count())->toBe(2)
            ->and(CityAlias::query()->where('city_id', $vienna->id)->where('alias', 'vienna-61568')->exists())->toBeTrue()
            ->and(City::query()->whereNotNull('osm_id')->count())->toBe(1);
    });

    it('leaves a group for a human when its city is already a hub of another name', function () {
        $wien = rebuildLegacyRow('wien', 'Wien', 'AUT', 'u2e');
        $vienna = rebuildLegacyRow('vienna', 'Vienna', 'DEU', 'u33');
        rebuildFakeCitySearch([
            'Vienna' => rebuildViennaResult(),
            'Wien' => rebuildViennaResult(),
        ]);

        $this->artisan('cityhubs:rebuild-canonical')
            ->assertSuccessful()
            ->expectsOutputToContain('conflict    wien: its city is already vienna, a hub of another name; left untouched')
            ->expectsOutputToContain('2 group(s): 0 merged (0 row(s) collapsed), 1 adopted, 0 already canonical, 0 unresolved, 1 conflict(s).');

        // Both rows are still there, and only one carries the identity.
        expect(City::count())->toBe(2)
            ->and($vienna->fresh()->osm_id)->toBe(61568)
            ->and($wien->fresh()->hasCanonicalIdentity())->toBeFalse()
            ->and($wien->fresh()->country)->toBe('AUT');
    });

    it('leaves a group for a human when one of its rows is already another city', function () {
        // "Frankfurt" names two cities; the registry already holds one of them.
        $frankfurt = rebuildLegacyRow('frankfurt', 'Frankfurt', 'DEU', 'u33');
        $frankfurtOder = City::factory()->canonical([
            'slug' => 'frankfurt-12345',
            'city' => 'Frankfurt',
            'country' => 'DEU',
            'osm_type' => 'R',
            'osm_id' => 12345,
            'osm_class' => 'boundary',
        ])->create();
        Location::factory()->inCity($frankfurtOder)->create();
        rebuildFakeCitySearch(['Frankfurt' => rebuildSearchResult('Frankfurt', 'de', 62373, 'Q1794', '50.1109221', '8.6821267')]);

        $this->artisan('cityhubs:rebuild-canonical')
            ->assertSuccessful()
            ->expectsOutputToContain('conflict    frankfurt: frankfurt-12345 already is another city; left untouched');

        expect(City::count())->toBe(2)
            ->and($frankfurt->fresh()->hasCanonicalIdentity())->toBeFalse()
            ->and($frankfurtOder->fresh()->osm_id)->toBe(12345)
            ->and(Location::query()->where('city_id', $frankfurtOder->id)->count())->toBe(1)
            ->and(CityAlias::count())->toBe(0);
    });

    it('leaves a group for a human when its rows carry two different objects', function () {
        // The dev registry's shape (round-3 validation finding 1): `berlin`
        // holds one Berlin object, `berlin-62422` the real city relation. Each
        // row has AN identity, so neither is a legacy row to adopt — and which
        // one may survive is not the command's call. The search answers the
        // object `berlin` holds, so the other row is the one "already another
        // city"; answered the other way round, the line would name `berlin`.
        $berlin = City::factory()->canonical([
            'slug' => 'berlin',
            'city' => 'Berlin',
            'country' => 'DEU',
            'osm_type' => 'R',
            'osm_id' => 1130093037,
            'osm_class' => 'boundary',
            'created_at' => now()->subDays(60),
        ])->create();
        $realBerlin = City::factory()->canonical([
            'slug' => 'berlin-62422',
            'city' => 'Berlin',
            'country' => 'DEU',
            'osm_type' => 'R',
            'osm_id' => 62422,
            'osm_class' => 'boundary',
            'wikidata_id' => 'Q64',
        ])->create();

        // One row, one object: still canonical, and still free of a request.
        City::factory()->canonical(['slug' => 'hamburg', 'city' => 'Hamburg', 'country' => 'DEU', 'osm_id' => 62782])->create();
        rebuildFakeCitySearch(['Berlin' => rebuildSearchResult('Berlin', 'de', 1130093037, 'Q950', '52.5173885', '13.3951309')]);

        $assertUntouched = function () use ($berlin, $realBerlin): void {
            expect(City::count())->toBe(3)
                ->and(CityAlias::count())->toBe(0)
                ->and($berlin->fresh()->slug)->toBe('berlin')
                ->and($berlin->fresh()->osm_id)->toBe(1130093037)
                ->and($realBerlin->fresh()->slug)->toBe('berlin-62422')
                ->and($realBerlin->fresh()->osm_id)->toBe(62422);
        };

        $this->artisan('cityhubs:rebuild-canonical', ['--dry-run' => true])
            ->assertSuccessful()
            ->expectsOutputToContain('conflict    berlin: berlin-62422 already is another city; left untouched')
            ->expectsOutputToContain('canonical   hamburg')
            ->expectsOutputToContain('2 group(s): 0 merged (0 row(s) collapsed), 0 adopted, 1 already canonical, 0 unresolved, 1 conflict(s). Dry run: nothing was written.');

        // One lookup — for Berlin only: the canonical group cost none.
        expect(rebuildSearchedNames())->toBe(['Berlin']);
        Http::assertSentCount(1);
        $assertUntouched();

        // The geocoder keeps a positive answer. Flush it, so the second run
        // is observed asking — not being answered from a cache the command
        // does not own.
        Cache::flush();

        $this->artisan('cityhubs:rebuild-canonical')
            ->assertSuccessful()
            ->expectsOutputToContain('conflict    berlin: berlin-62422 already is another city; left untouched')
            ->expectsOutputToContain('canonical   hamburg')
            ->expectsOutputToContain('2 group(s): 0 merged (0 row(s) collapsed), 0 adopted, 1 already canonical, 0 unresolved, 1 conflict(s).');

        // Still one lookup per run, still none for Hamburg.
        expect(rebuildSearchedNames())->toBe(['Berlin', 'Berlin']);
        Http::assertSentCount(2);
        $assertUntouched();
    });

    it('runs cleanly against an empty registry', function () {
        rebuildFakeCitySearch([]);

        $this->artisan('cityhubs:rebuild-canonical')
            ->assertSuccessful()
            ->expectsOutputToContain('0 group(s): 0 merged (0 row(s) collapsed), 0 adopted, 0 already canonical, 0 unresolved, 0 conflict(s).');

        Http::assertNothingSent();
    });
});

describe('CityRegistryService::adoptCanonical', function () {
    it('fills identity, country and centroid on a legacy row and leaves slug, name and curation alone', function () {
        rebuildFakeCitySearch([]);
        $legacy = City::factory()->create([
            'slug' => 'vienna',
            'city' => 'Vienna',
            'country' => 'DEU',
            'region_prefix' => 'u33',
            'featured' => true,
            'curation_state' => 'curated',
        ]);

        $city = app(CityRegistryService::class)->adoptCanonical($legacy, rebuildViennaLookup());

        expect($city->id)->toBe($legacy->id)
            ->and($city->slug)->toBe('vienna')
            ->and($city->city)->toBe('Vienna')
            ->and($city->country)->toBe('AUT')
            ->and($city->osm_type)->toBe('R')
            ->and($city->osm_id)->toBe(61568)
            ->and($city->osm_class)->toBe('boundary')
            ->and($city->wikidata_id)->toBe('Q1741')
            ->and($city->latitude)->toBe('48.2084900')
            ->and($city->longitude)->toBe('16.3731200')
            ->and($city->geohash_4)->toBe('u2ed')
            ->and($city->region_prefix)->toBe('u2e')
            ->and($city->featured)->toBeTrue()
            ->and($city->curation_state)->toBe('curated')
            ->and(City::count())->toBe(1)
            ->and($legacy->fresh()->hasCanonicalIdentity())->toBeTrue();

        Http::assertNothingSent();
    });

    it('gives a legacy hub the names OpenStreetMap has for it, and teaches the alias book the local name', function () {
        rebuildFakeCitySearch([]);
        // The production shape: a row typed as "Vienna", adopted as Wien, AUT, R109166.
        $legacy = City::factory()->create(['slug' => 'vienna', 'city' => 'Vienna', 'country' => 'DEU']);

        $city = app(CityRegistryService::class)->adoptCanonical($legacy, rebuildViennaLookup([
            'name' => 'Wien',
            'names' => ['en' => 'Vienna', 'de' => 'Wien'],
        ]));

        expect($city->slug)->toBe('vienna')
            ->and($city->city)->toBe('Vienna')
            ->and($city->displayNames())->toEqual(['en' => 'Vienna', 'de' => 'Wien'])
            ->and(CityAlias::query()->where('normalized_key', 'wien')->value('city_id'))->toBe($city->id);

        Http::assertNothingSent();
    });

    it('refuses a row that already carries an identity, and writes nothing', function () {
        $canonical = City::factory()->canonical(['slug' => 'berlin', 'city' => 'Berlin', 'osm_id' => 62422])->create();

        expect(fn () => app(CityRegistryService::class)->adoptCanonical($canonical, rebuildViennaLookup()))
            ->toThrow(CityIdentityConflict::class, 'berlin');

        expect($canonical->fresh()->osm_id)->toBe(62422)
            ->and($canonical->fresh()->country)->toBe('DEU');
    });

    it('refuses a lookup whose object another row owns, and writes nothing', function () {
        $legacy = City::factory()->create(['slug' => 'wien', 'city' => 'Wien', 'country' => 'AUT']);
        City::factory()->canonical(['slug' => 'vienna', 'city' => 'Vienna', 'country' => 'AUT', 'osm_type' => 'R', 'osm_id' => 61568, 'osm_class' => 'boundary'])->create();

        expect(fn () => app(CityRegistryService::class)->adoptCanonical($legacy, rebuildViennaLookup()))
            ->toThrow(CityIdentityConflict::class, 'vienna');

        expect($legacy->fresh()->hasCanonicalIdentity())->toBeFalse()
            ->and(City::count())->toBe(2);
    });

    it('refuses a lookup that does not identify a locatable object', function (array $lookup) {
        $legacy = City::factory()->create(['slug' => 'vienna', 'city' => 'Vienna']);

        expect(fn () => app(CityRegistryService::class)->adoptCanonical($legacy, $lookup))
            ->toThrow(InvalidArgumentException::class);

        expect($legacy->fresh()->hasCanonicalIdentity())->toBeFalse();
    })->with([
        'no OSM id' => [rebuildViennaLookup(['osm_id' => null])],
        'no OSM class' => [rebuildViennaLookup(['osm_class' => null])],
        'no name' => [rebuildViennaLookup(['name' => null])],
        'no coordinates' => [rebuildViennaLookup(['latitude' => null])],
    ]);
});
