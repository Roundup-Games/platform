<?php

use App\Models\City;
use App\Models\CityAlias;
use App\Models\CityCell;
use App\Models\Location;
use App\Models\User;
use App\Services\CityMergeService;
use App\Services\CityRegistryService;
use App\Services\Geohash;
use App\Support\CityNormalizer;
use Illuminate\Support\Facades\Cache;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

//
// City matching + merges (D174): confirmed merges create alias rules; the
// city suggest endpoint resolves aliases and transliterations to the
// surviving entity. Saving a Location links nothing (D366): a merged or
// transliterated spelling is stored as typed, with no hub, is still
// suggested against the surviving hub, and joins a hub only when an intake
// flow calls CityRegistryService::linkToCity(). Trigram stays
// suggestions-only.
//
// Coordinates pin regions (test convention): Berlin 52.52/13.405 -> u33,
// Munich 48.1351/11.582 -> u28, Hamburg 53.5511/9.9937 -> u1x.
function aliasLocation(string $city, float $lat, float $lng, array $overrides = []): Location
{
    return Location::factory()->create(array_merge([
        'city' => $city,
        'country' => 'DEU',
        'latitude' => $lat,
        'longitude' => $lng,
    ], $overrides));
}

/** The München hub (slug munchen, u28) — a registry row the test creates explicitly (D359). */
function aliasMunichHub(): City
{
    return createHubCity('München', 48.1351, 11.582);
}

/**
 * Map the geohash-5 cell of a point onto a city, the way a resolved cell
 * is cached: linkToCity() then resolves the cell from city_cells and
 * makes no geocoder request (stray requests are blocked in tests).
 */
function aliasSeedCell(float $lat, float $lng, City $city): void
{
    CityCell::query()->createOrFirst(
        ['geohash' => Geohash::tilePrefix($lat, $lng, 5)],
        ['city_id' => $city->id],
    );
}

// Hub-fixture serialization: see serializeCityRegistryWrites() in tests/Pest.php.
// File-level on purpose: several cases hold one hub, or a seeded cell, while
// creating a second.
beforeEach(fn () => serializeCityRegistryWrites());

describe('CityNormalizer', function () {
    it('folds umlauts and transliterations into one key', function () {
        expect(CityNormalizer::key('München'))->toBe('munchen')
            ->and(CityNormalizer::key('Muenchen'))->toBe('munchen')
            ->and(CityNormalizer::key(' muenchen '))->toBe('munchen')
            ->and(CityNormalizer::key('Köln'))->toBe('koln')
            ->and(CityNormalizer::key('Koeln'))->toBe('koln');
    });
});

describe('alias resolution on the write path', function () {
    it('stores a merged spelling unlinked when a location is saved, suggests the surviving hub, and links it only on an explicit call', function () {
        // The real München hub, with its evidence.
        $mucCity = aliasMunichHub();
        Location::factory()->inCity($mucCity)->create(['latitude' => 48.1351, 'longitude' => 11.582]);
        $registryRows = City::query()->count();

        // Admin merged a "munchin" duplicate into München once.
        $munchin = City::create(['slug' => 'munchin', 'city' => 'munchin', 'country' => 'DEU', 'region_prefix' => 'u28', 'curation_state' => 'discovered']);
        app(CityMergeService::class)->merge($munchin, $mucCity->fresh());

        // Next user types the merged spelling: saving the location writes
        // no link and no registry row (D366). The alias is what the
        // suggest endpoint offers — not something a save acts on.
        $next = aliasLocation('munchin', 48.1500, 11.5900);

        expect($next->fresh()->city_id)->toBeNull()
            ->and(City::query()->where('slug', 'munchin')->doesntExist())
            ->and(City::query()->count())->toBe($registryRows)
            ->and(CityAlias::query()->where('normalized_key', 'munchin')->where('city_id', $mucCity->id)->exists())->toBeTrue();

        // The merged spelling is still suggested against the surviving hub.
        get('/api/v1/cities/suggest?q=munchin')
            ->assertOk()
            ->assertJsonPath('suggestions.0.slug', 'munchen');

        // An intake flow links it explicitly: the cell resolves to the
        // surviving hub, and only then does the location join it.
        aliasSeedCell(48.1500, 11.5900, $mucCity);
        app(CityRegistryService::class)->linkToCity($next);

        expect($next->fresh()->city_id)->toBe($mucCity->id)
            ->and(City::query()->count())->toBe($registryRows); // still no duplicate
    });

    it('leaves a ue-transliteration unlinked on save and still suggests the hub it names (normalized slug tier)', function () {
        $mucCity = aliasMunichHub();

        $variant = aliasLocation('Muenchen', 48.1500, 11.5900);

        // No admin action and no save-time matching: the spelling is
        // stored as typed, unlinked, with no second registry row.
        expect($variant->fresh()->city_id)->toBeNull()
            ->and(City::query()->where('slug', 'muenchen')->doesntExist());

        // The normalized-exact tier still guides intake toward the hub.
        get('/api/v1/cities/suggest?q=Muenchen')
            ->assertOk()
            ->assertJsonPath('suggestions.0.slug', 'munchen');
    });
});

describe('CityMergeService', function () {
    it('moves locations, absorbs aliases, deletes the source, and flushes caches', function () {
        Cache::flush();
        $target = City::create(['slug' => 'berlin', 'city' => 'Berlin', 'country' => 'DEU', 'region_prefix' => 'u33', 'curation_state' => 'curated']);
        $source = City::create(['slug' => 'berlin-oh', 'city' => 'Berlin Oh', 'country' => 'DEU', 'region_prefix' => 'u33', 'curation_state' => 'discovered']);

        $a = Location::factory()->create(['city' => 'Berlin Oh', 'country' => 'DEU', 'latitude' => 52.52, 'longitude' => 13.405]);
        Location::query()->whereKey($a->id)->update(['city_id' => $source->id]);

        Cache::set('city-hubs:summary:berlin-oh', ['status' => 'ok', 'summary' => null]);

        app(CityMergeService::class)->merge($source->fresh(), $target->fresh());

        expect($a->fresh()->city_id)->toBe($target->id)
            ->and(City::query()->whereKey($source->id)->doesntExist())
            ->and(CityAlias::query()->where('city_id', $target->id)->where('normalized_key', 'berlin-oh')->exists())->toBeTrue()
            ->and(Cache::get('city-hubs:summary:berlin-oh'))->toBeNull();

        // The alias now surfaces future typed input at the surviving hub —
        // through the suggest endpoint, not through a save: the location
        // is stored as typed and unlinked (D366).
        $later = aliasLocation('Berlin Oh', 52.53, 13.41);
        expect($later->fresh()->city_id)->toBeNull();

        get('/api/v1/cities/suggest?q=Berlin Oh')
            ->assertOk()
            ->assertJsonPath('suggestions.0.slug', 'berlin');
    });

    it("moves the merged hub's members to the surviving hub and derives their hub columns from its centroid, leaving a neighborhood member's cell alone", function () {
        $target = createHubCity('Berlin', 52.5173885, 13.3951309);
        $source = City::create(['slug' => 'berlin-oh', 'city' => 'Berlin Oh', 'country' => 'DEU', 'region_prefix' => 'u33', 'curation_state' => 'discovered']);
        $hubMember = User::factory()->withHomeArea($source)->create();
        $neighborhoodMember = User::factory()->withHomeArea($source, 'u33dc')->create();

        app(CityMergeService::class)->merge($source->fresh(), $target->fresh());

        expect($hubMember->fresh()->home_city_id)->toBe($target->id)
            ->and($hubMember->fresh()->home_latitude)->toBe('52.5173885')
            ->and($hubMember->fresh()->home_geohash_5)->toBe('u33db');

        expect($neighborhoodMember->fresh()->home_city_id)->toBe($target->id)
            ->and($neighborhoodMember->fresh()->home_latitude)->toBe('52.5366211')
            ->and($neighborhoodMember->fresh()->home_geohash_5)->toBe('u33dc');
    });

    it('re-points merged tombstones too, so a tombstone never blocks the source hub from being deleted', function () {
        $target = City::create(['slug' => 'berlin', 'city' => 'Berlin', 'country' => 'DEU', 'region_prefix' => 'u33', 'curation_state' => 'curated']);
        $source = City::create(['slug' => 'berlin-oh', 'city' => 'Berlin Oh', 'country' => 'DEU', 'region_prefix' => 'u33', 'curation_state' => 'discovered']);

        $live = aliasLocation('Berlin Oh', 52.52, 13.405);
        $tombstone = Location::factory()->mergedInto($live)->create([
            'city' => 'Berlin Oh',
            'country' => 'DEU',
            'latitude' => 52.52,
            'longitude' => 13.405,
        ]);
        Location::withoutGlobalScope('unmerged')->whereKey([$live->id, $tombstone->id])->update(['city_id' => $source->id]);

        // locations_city_id_foreign is ON DELETE RESTRICT: a tombstone left on
        // the source hub (invisible to the scoped read) would fail the delete.
        app(CityMergeService::class)->merge($source->fresh(), $target->fresh());

        expect($live->fresh()->city_id)->toBe($target->id)
            ->and(Location::withoutGlobalScope('unmerged')->find($tombstone->id)?->city_id)->toBe($target->id)
            ->and(City::query()->whereKey($source->id)->doesntExist())->toBeTrue();
    });

    it('refuses to merge a hub into itself', function () {
        $city = City::create(['slug' => 'selfmerge', 'city' => 'Selfmerge', 'country' => 'DEU', 'region_prefix' => 'u33', 'curation_state' => 'discovered']);

        expect(fn () => app(CityMergeService::class)->merge($city, $city))
            ->toThrow(InvalidArgumentException::class);
    });
});

describe('suggest endpoint', function () {
    it('ranks alias and normalized hits first, trigram as suggestions', function () {
        seedRoles();
        $admin = User::factory()->create();
        $admin->assignRole('Platform Admin');
        actingAs($admin);

        aliasMunichHub(); // munchen hub

        // "Muenchen": normalized-exact tier — suggests the München hub.
        $response = get('/api/v1/cities/suggest?q=Muenchen');
        $suggestions = $response->json('suggestions');
        expect($suggestions)->not->toBeEmpty()
            ->and($suggestions[0]['slug'])->toBe('munchen');

        // Typos: trigram tier — a suggestion, never an auto-merge.
        // (Exonyms like 'Munich' vs 'München' are below trigram similarity
        // — that is the geocoder precedence path, deliberately not fuzzy.)
        $response = get('/api/v1/cities/suggest?q=Münchn');
        expect(collect($response->json('suggestions'))->pluck('slug'))->toContain('munchen');

        // Post-merge alias surfaces exactly like an exact hit.
        $munchin = City::create(['slug' => 'munchin', 'city' => 'munchin', 'country' => 'DEU', 'region_prefix' => 'u28', 'curation_state' => 'discovered']);
        app(CityMergeService::class)->merge($munchin, City::query()->where('slug', 'munchen')->first());

        $response = get('/api/v1/cities/suggest?q=munchin');
        $suggestions = $response->json('suggestions');
        expect($suggestions)->not->toBeEmpty()
            ->and($suggestions[0]['slug'])->toBe('munchen');
    });

    it('returns nothing for very short queries', function () {
        seedRoles();
        $admin = User::factory()->create();
        $admin->assignRole('Platform Admin');
        actingAs($admin);

        get('/api/v1/cities/suggest?q=mu')
            ->assertOk()
            ->assertJson(['suggestions' => []]);
    });
});
