<?php

namespace App\Console\Commands;

use App\Models\City;
use App\Models\Location;
use App\Services\CityDirectoryService;
use App\Services\CityRegistryService;
use App\Services\Geohash;
use App\Services\SeoCacheService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Scheduled city-hub recompute (M062 / 62-04-T07).
 *
 * Keeps the city-hub surfaces fresh between observer flushes: per-request
 * caching (62-01) rides a TTL and the CityHubCacheObserver (62-03-T04)
 * covers only Game/Event/Location/City saves — drift that bypasses model
 * events (mass updates, campaign-session changes, threshold edits) would
 * otherwise linger in the per-city summary caches up to the 900s TTL and
 * in the cached sitemap up to 30 minutes.
 *
 * For every known city slug: forget() the cached resolution, then
 * resolveCity() to re-warm it with fresh counts. Negative resolutions
 * (unknown, ambiguous, hidden) are sentinel-cached by the same call — a
 * hidden curated city costs one cached lookup and stays hidden everywhere
 * (the hub guard, the sitemap, the rail) because curation is enforced
 * inside the resolution. Curated City rows get their snapshot columns
 * (upcoming_activity_count, verified_venues_count, recomputed_at) updated
 * from the freshly computed summary via a surgical column-targeted mass
 * update — no model events, so it cannot re-flush the cache this command
 * just warmed, and no hydrate-and-save, so concurrent admin curation edits
 * (intro, featured, region_prefix) are never overwritten with stale
 * in-memory attributes.
 *
 * members_count (S03-T05) rides the same update, and every row gets it on
 * every run: it is the number of members based in the city, asked of
 * CityDirectoryService::memberCount() — the count the resolution carries
 * to the hub page. It is a fact about the registry row rather than about
 * the hub page, so a row that resolves to no summary (hidden, or no
 * linked locations) gets it too, in an update of its own: the admin table
 * must never show a stale number.
 *
 * The same update keeps two more things in step. The region columns
 * (geohash_4, region_prefix) follow the centroid whenever the row carries
 * one — the derivation CityRegistryService applies when it resolves a
 * city, re-applied so a row never drifts from its own coordinates. The
 * display labels (city, country) depend on what the row is (D359): a
 * canonical row IS the truth, so its name and country are never
 * overwritten; a legacy row without an identity keeps taking the most
 * frequent city/country among its linked locations.
 *
 * Finishes by invalidating the cities sub-sitemap and the sitemap index so
 * qualifying-set changes (a city crossing a threshold) surface on the next
 * crawl, and logs a structured cityhubs.recomputed line for ops.
 *
 * Usage:
 *   php artisan cityhubs:recompute
 */
class RecomputeCityHubSummaries extends Command
{
    /** Length of the geohash recorded on a city: its centroid's cell. */
    private const CENTROID_GEOHASH_LENGTH = 4;

    protected $signature = 'cityhubs:recompute';

    protected $description = 'Re-warm every known city summary cache, refresh curated-city snapshot columns, and invalidate the cities sitemap';

    public function handle(): int
    {
        $startedAt = now();

        $cityDirectory = app(CityDirectoryService::class);

        $slugs = $cityDirectory->citySlugs();

        // Curated rows keyed by slug up front — one query instead of one
        // per slug, and a stable in-memory row per city for the loop.
        $curated = City::query()
            ->whereIn('slug', $slugs)
            ->get()
            ->keyBy('slug');

        $snapshots = 0;

        foreach ($slugs as $slug) {
            $cityDirectory->forget($slug);

            $summary = $cityDirectory->resolveCity($slug);

            $city = $curated->get($slug);

            // No registry row for the slug: nothing to snapshot — the cache
            // re-warm above is the whole job.
            if ($city === null) {
                continue;
            }

            // Every row gets its member count on every run. It is a fact
            // about the registry row, not about the hub page, so a row that
            // resolves to no summary (hidden, or no linked locations) must
            // not keep a stale number: the count comes from the service
            // directly, for every row alike.
            $members = $cityDirectory->memberCount($city);

            // No summary (a hidden row, or one without linked locations):
            // only the member count is written — the activity counts and
            // the labels stay as they are.
            if ($summary === null) {
                City::query()->whereKey($city->getKey())->update(['members_count' => $members]);

                $snapshots++;

                continue;
            }

            City::query()->whereKey($city->getKey())->update([
                'upcoming_activity_count' => $summary->upcomingActivityCount(),
                'verified_venues_count' => $summary->verifiedVenuesCount,
                'members_count' => $members,
                'recomputed_at' => now(),
                ...$this->refreshedLabels($city),
                ...$this->refreshedRegion($city),
            ]);

            if ($city->locations()->doesntExist()) {
                Log::warning('cityhubs.orphaned_registry_row', [
                    'slug' => $slug,
                    'city_id' => $city->getKey(),
                    'hint' => 'Registry row has no linked locations (cluster moved or data pruned); hide it or investigate before it confuses triage.',
                ]);
            }

            $snapshots++;
        }

        app(SeoCacheService::class)->forgetSitemap('cities');
        app(SeoCacheService::class)->forgetIndex();

        $durationMs = (int) $startedAt->diffInMilliseconds(now());

        Log::info('cityhubs.recomputed', [
            'cities' => $slugs->count(),
            'snapshots' => $snapshots,
            'duration_ms' => $durationMs,
        ]);

        $this->info(
            "Recomputed {$slugs->count()} city summary cache(s), "
            ."updated {$snapshots} snapshot(s), cleared the cities sitemap in {$durationMs}ms."
        );

        return self::SUCCESS;
    }

    /**
     * The display labels a run writes back — none for a canonical row.
     *
     * A canonical row is the truth (D359): its name and country are the
     * OSM object's. The typed labels its locations carry are not evidence
     * about it — on a legacy row they are exactly the wrong countries the
     * rebuild command corrects — so they never overwrite them. A row that
     * carries no identity yet keeps the derivation: the most frequent
     * city/country among its linked locations keeps the label in step
     * without an admin visit.
     *
     * @return array{city?: string|null, country?: string|null}
     */
    private function refreshedLabels(City $city): array
    {
        if ($city->hasCanonicalIdentity()) {
            return [];
        }

        return [
            'city' => $this->mostFrequent($this->locationColumn($city, 'city')) ?? $city->city,
            'country' => $this->mostFrequent($this->locationColumn($city, 'country')) ?? $city->country,
        ];
    }

    /**
     * The region columns a run writes back from the centroid — none for a
     * row without one. geohash_4 is the centroid's cell and region_prefix
     * its first characters, exactly as CityRegistryService derives them when
     * it resolves a city.
     *
     * @return array{geohash_4?: string, region_prefix?: string}
     */
    private function refreshedRegion(City $city): array
    {
        if ($city->latitude === null || $city->longitude === null) {
            return [];
        }

        $geohash = Geohash::tilePrefix((float) $city->latitude, (float) $city->longitude, self::CENTROID_GEOHASH_LENGTH);

        return [
            'geohash_4' => $geohash,
            'region_prefix' => Str::substr($geohash, 0, CityRegistryService::CLUSTER_GEOHASH_PREFIX_LENGTH),
        ];
    }

    /**
     * @return Collection<int, string|null>
     */
    private function locationColumn(City $city, string $column): Collection
    {
        return $city->locations()
            ->get([$column])
            ->map(fn (Location $location): ?string => is_string($value = $location->getAttribute($column)) ? $value : null);
    }

    /**
     * @param  Collection<int, string|null>  $values
     */
    private function mostFrequent(Collection $values): ?string
    {
        $top = $values
            ->filter(fn ($value): bool => filled($value))
            ->countBy()
            ->sortDesc()
            ->keys()
            ->first();

        return is_string($top) ? $top : null;
    }
}
