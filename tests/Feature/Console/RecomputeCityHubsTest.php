<?php

use App\Models\City;
use App\Models\Game;
use App\Models\Location;
use App\Models\User;
use App\Services\CityDirectoryService;
use App\Services\SeoCacheService;
use Illuminate\Support\Facades\Cache;

/**
 * cityhubs:recompute (M062 / 62-04-T07): re-warms every known city summary
 * cache, refreshes curated-city snapshot columns, and invalidates the
 * cities sitemap — the scheduled freshness path for drift that bypasses
 * model events (mass updates, campaign-session changes) and therefore
 * rides neither the observer (62-03-T04) nor per-request caching (62-01).
 *
 * Helpers are top-level with a recompute- prefix: sibling Console tests
 * share the global namespace, so names must not collide with
 * seedDriftSweepFixtures() etc. (LocationDriftSweepTest's convention).
 *
 * A hub is a registry row (D359): the test creates it with createHubCity()
 * and attaches its locations with inCity(). Saving a Location links nothing
 * and writes no registry row (D366).
 *
 * Coordinates pin geohash regions deterministically (same map as
 * CityDirectoryServiceTest): Berlin 52.5200/13.4050 -> u33 (cell u33d),
 * Hamburg 53.5511/9.9937 -> u1x.
 */
function recomputeCityLocation(City $city, float $lat, float $lng, array $overrides = []): Location
{
    return Location::factory()->inCity($city)->create(array_merge([
        'latitude' => $lat,
        'longitude' => $lng,
    ], $overrides));
}

function recomputeUpcomingGame(?Location $location, array $overrides = []): Game
{
    return Game::factory()->create(array_merge([
        'location_id' => $location?->id,
        'date_time' => now()->addDays(3),
    ], $overrides));
}

// Hub-fixture serialization: see serializeCityRegistryWrites() in tests/Pest.php.
// 'Drops a hidden city…' holds berlin when it asks for hamburg; its Console
// sibling RebuildCanonicalCityHubsTest asks for berlin while holding hamburg.
beforeEach(function () {
    serializeCityRegistryWrites();
    Cache::flush();
});

describe('cityhubs:recompute command', function () {
    it('re-warms a stale summary cache with current data in both directions', function () {
        $berlin = recomputeCityLocation(createHubCity('Berlin', 52.5200, 13.4050), 52.5200, 13.4050);
        recomputeUpcomingGame($berlin);
        recomputeUpcomingGame($berlin);
        recomputeUpcomingGame($berlin);

        $service = app(CityDirectoryService::class);

        expect($service->resolveCity('berlin')->upcomingGamesCount)->toBe(3);

        // Drift that bypasses model events (mass QueryBuilder update — the
        // campaign-side class): nothing flushes the summary, so inside the
        // TTL the cached counts still win.
        Game::query()->where('location_id', $berlin->id)->update(['date_time' => now()->subDay()]);

        expect($service->resolveCity('berlin')->upcomingGamesCount)->toBe(3);

        $this->artisan('cityhubs:recompute')
            ->assertSuccessful()
            ->expectsOutputToContain('Recomputed');

        // Post-run resolution reflects current data: the sessions aged out.
        expect($service->resolveCity('berlin')->upcomingGamesCount)->toBe(0);

        // And back up: new activity added via another eventless mass update
        // is surfaced by a second run (the re-warm is not one-shot).
        Game::query()->where('location_id', $berlin->id)->update(['date_time' => now()->addDays(2)]);

        expect($service->resolveCity('berlin')->upcomingGamesCount)->toBe(0);

        $this->artisan('cityhubs:recompute')->assertSuccessful();

        expect($service->resolveCity('berlin')->upcomingGamesCount)->toBe(3);
    });

    it('updates curated city snapshot columns from the recomputed summary, surgically', function () {
        $berlinCity = createHubCity('Berlin', 52.5200, 13.4050);
        $berlin = recomputeCityLocation($berlinCity, 52.5200, 13.4050);
        recomputeUpcomingGame($berlin);
        recomputeUpcomingGame($berlin);
        recomputeUpcomingGame($berlin);

        createVerifiedVenue(['latitude' => 52.5250, 'longitude' => 13.4100], $berlinCity);
        createVerifiedVenue(['latitude' => 52.5300, 'longitude' => 13.4200], $berlinCity);

        // Curate the discovered registry row (D171: rows are edited,
        // never created) and plant stale sentinel values proving the run
        // overwrites them.
        $city = City::query()->where('slug', 'berlin')->firstOrFail();
        $city->setTranslations('intro', ['en' => 'Berlin intro EN', 'de' => 'Berlin Intro DE']);
        $city->forceFill([
            'upcoming_activity_count' => 99,
            'verified_venues_count' => 99,
            'recomputed_at' => null,
        ])->save();

        $this->artisan('cityhubs:recompute')->assertSuccessful();

        $fresh = $city->fresh();

        expect($fresh->upcoming_activity_count)->toBe(3)
            ->and($fresh->verified_venues_count)->toBe(2)
            ->and($fresh->recomputed_at)->not->toBeNull();

        // Surgical: only the snapshot columns move — curation survives
        // (toEqual: PostgreSQL jsonb reorders translation keys, 'de' < 'en').
        expect($fresh->getTranslations('intro'))->toEqual(['en' => 'Berlin intro EN', 'de' => 'Berlin Intro DE'])
            ->and($fresh->featured)->toBeFalse()
            ->and($fresh->hidden)->toBeFalse();
    });

    // The member count (S03-T05): members based in a hub — its
    // non-anonymised members, by home area — snapshotted as they are.

    it('snapshots the real number of members based in each city', function () {
        $berlinCity = createHubCity('Berlin', 52.5200, 13.4050);
        recomputeCityLocation($berlinCity, 52.5200, 13.4050);
        $hamburgCity = createHubCity('Hamburg', 53.5511, 9.9937);
        recomputeCityLocation($hamburgCity, 53.5511, 9.9937);

        // Four members based in Berlin — three on the hub, one refined to a
        // neighborhood of it — and one in Hamburg.
        User::factory()->count(3)->withHomeArea($berlinCity)->create();
        User::factory()->withHomeArea($berlinCity, 'u33d9')->create();
        User::factory()->withHomeArea($hamburgCity)->create();

        // A member with no home area, and an anonymized account whose row
        // still names a hub: neither is anyone based anywhere.
        User::factory()->create();
        $anonymized = User::factory()->withHomeArea($berlinCity)->create();
        $anonymized->forceFill(['anonymized_at' => now()])->saveQuietly();

        // Stale planted values: the run overwrites them.
        City::query()->whereKey($berlinCity->getKey())->update(['members_count' => 99]);
        City::query()->whereKey($hamburgCity->getKey())->update(['members_count' => 99]);

        $this->artisan('cityhubs:recompute')->assertSuccessful();

        expect($berlinCity->fresh()->members_count)->toBe(4)
            ->and($hamburgCity->fresh()->members_count)->toBe(1);
    });

    it('writes a real zero for a city without members, over a stale value', function () {
        $berlinCity = createHubCity('Berlin', 52.5200, 13.4050);
        recomputeUpcomingGame(recomputeCityLocation($berlinCity, 52.5200, 13.4050));

        City::query()->whereKey($berlinCity->getKey())->update(['members_count' => 7]);

        $this->artisan('cityhubs:recompute')->assertSuccessful();

        // Zero, not null: the count is known, and it is none.
        expect($berlinCity->fresh()->members_count)->toBe(0);
    });

    it('refreshes the member count of a hidden hub that has no summary to snapshot', function () {
        $hamburgCity = createHubCity('Hamburg', 53.5511, 9.9937);
        $hamburg = recomputeCityLocation($hamburgCity, 53.5511, 9.9937);
        recomputeUpcomingGame($hamburg);
        recomputeUpcomingGame($hamburg);
        recomputeUpcomingGame($hamburg);

        User::factory()->withHomeArea($hamburgCity)->create();

        // Curated hidden: the row resolves to no summary — and its planted
        // member count must not be left to go stale.
        City::query()->where('slug', 'hamburg')->update(['hidden' => true, 'members_count' => 99]);

        $this->artisan('cityhubs:recompute')->assertSuccessful();

        $fresh = $hamburgCity->fresh();

        expect($fresh->members_count)->toBe(1)
            // The rest of the row is not the run's to write without a summary.
            ->and($fresh->hidden)->toBeTrue()
            ->and($fresh->upcoming_activity_count)->toBeNull()
            ->and($fresh->recomputed_at)->toBeNull();
    });

    it('drops a hidden city from the post-run qualifying set while a visible one stays', function () {
        $berlin = recomputeCityLocation(createHubCity('Berlin', 52.5200, 13.4050), 52.5200, 13.4050);
        recomputeUpcomingGame($berlin);
        recomputeUpcomingGame($berlin);
        recomputeUpcomingGame($berlin);

        // Naturally qualifying on sessions, but curated hidden — hidden
        // beats every other flag on every public surface (62-04).
        $hamburg = recomputeCityLocation(createHubCity('Hamburg', 53.5511, 9.9937), 53.5511, 9.9937);
        recomputeUpcomingGame($hamburg);
        recomputeUpcomingGame($hamburg);
        recomputeUpcomingGame($hamburg);

        City::query()->where('slug', 'hamburg')->update(['hidden' => true]); // curate the registry row

        $this->artisan('cityhubs:recompute')->assertSuccessful();

        $service = app(CityDirectoryService::class);

        // The hidden sentinel is cached by the run: one cached lookup.
        expect($service->resolveCity('hamburg'))->toBeNull()
            ->and($service->resolveStatus('hamburg'))->toBe(CityDirectoryService::STATUS_HIDDEN)
            // The post-run qualifying set contains the visible city and
            // NOT the hidden one (Berlin's snapshot row is uncurated here,
            // so no City row muddies the assertion).
            ->and($service->qualifyingCities()->pluck('slug')->sort()->values()->all())->toBe(['berlin']);
    });

    it('clears the cities sitemap and sitemap index caches after the run', function () {
        // Fixtures first: Location/Game saves flush the cities sitemap and
        // index via CityHubCacheObserver (62-03-T04), so the pre-warm below
        // must come after seeding or it never survives to the assertion.
        recomputeUpcomingGame(recomputeCityLocation(createHubCity('Berlin', 52.5200, 13.4050), 52.5200, 13.4050));

        $seo = app(SeoCacheService::class);

        // Pre-warm both caches the way a real request would.
        $seo->setSitemap('cities', '<urlset><url><loc>https://example.test/cities/berlin</loc></url></urlset>');
        $seo->setIndex('<sitemapindex><sitemap><loc>https://example.test/sitemap-cities.xml</loc></sitemap></sitemapindex>');

        expect($seo->getSitemap('cities'))->not->toBeNull()
            ->and($seo->getIndex())->not->toBeNull();

        $this->artisan('cityhubs:recompute')->assertSuccessful();

        expect($seo->getSitemap('cities'))->toBeNull()
            ->and($seo->getIndex())->toBeNull();
    });

    it('runs cleanly against an empty city universe', function () {
        $this->artisan('cityhubs:recompute')
            ->assertSuccessful()
            ->expectsOutputToContain('0 city summary cache(s)');
    });

    // The canonical object is the truth (D359). Typed labels on linked
    // locations are not evidence about it — on a legacy row they are
    // exactly the wrong countries the rebuild command corrects.

    it('never overwrites a canonical city\'s name and country with the typed labels of its locations', function () {
        $berlinCity = createHubCity('Berlin', 52.5200, 13.4050);
        recomputeCityLocation($berlinCity, 52.5200, 13.4050, ['city' => 'Westberlin', 'country' => 'FRA']);
        recomputeCityLocation($berlinCity, 52.5250, 13.4100, ['city' => 'Westberlin', 'country' => 'FRA']);

        $this->artisan('cityhubs:recompute')->assertSuccessful();

        $fresh = $berlinCity->fresh();

        expect($fresh->city)->toBe('Berlin')
            ->and($fresh->country)->toBe('DEU')
            // The snapshot columns still move — only the labels are protected.
            ->and($fresh->recomputed_at)->not->toBeNull();
    });

    it('refreshes geohash_4 and region_prefix from the centroid', function () {
        $berlinCity = createHubCity('Berlin', 52.5200, 13.4050);
        recomputeCityLocation($berlinCity, 52.5200, 13.4050);

        // A stale region on the row: the centroid says u33d / u33.
        City::query()->whereKey($berlinCity->getKey())->update(['geohash_4' => 'zzzz', 'region_prefix' => 'zzz']);

        $this->artisan('cityhubs:recompute')->assertSuccessful();

        $fresh = $berlinCity->fresh();

        expect($fresh->geohash_4)->toBe('u33d')
            ->and($fresh->region_prefix)->toBe('u33');
    });

    it('still takes the labels of a legacy row from its linked locations and leaves its region alone', function () {
        // A legacy row: typed text and a region, no identity and no centroid.
        $legacy = City::factory()->create([
            'slug' => 'bremen',
            'city' => 'Bremenia',
            'country' => 'NLD',
            'region_prefix' => 'u1q',
        ]);
        recomputeCityLocation($legacy, 53.0793, 8.8017, ['city' => 'Bremen', 'country' => 'DEU']);
        recomputeCityLocation($legacy, 53.0793, 8.8017, ['city' => 'Bremen', 'country' => 'DEU']);

        $this->artisan('cityhubs:recompute')->assertSuccessful();

        $fresh = $legacy->fresh();

        expect($fresh->city)->toBe('Bremen')
            ->and($fresh->country)->toBe('DEU')
            // Nothing to derive a region from: the row keeps what it has.
            ->and($fresh->geohash_4)->toBeNull()
            ->and($fresh->region_prefix)->toBe('u1q');
    });
});
