<?php

namespace App\Services;

use App\Models\City;
use App\Models\CityAlias;
use App\Models\CityCell;
use App\Models\Location;
use App\Support\CityNormalizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Admin-confirmed city merges (D174): moves every location of the source
 * hub to the target hub, moves the source's members with it, re-points the
 * source's cached cells, absorbs the source's aliases, records the source's
 * name (plus its raw variants) as aliases of the target, and deletes the
 * now-empty source row. The alias rules mean the merged spelling keeps
 * resolving to the surviving entity through the city suggest endpoint —
 * merges are learned from, not just performed once.
 *
 * Identity of the TARGET never changes: its slug, curation, and SEO stay
 * as they are. The merge is one transaction; caches for both slugs and
 * the cities sitemap are flushed on completion.
 */
class CityMergeService
{
    public function __construct(
        private readonly CityDirectoryService $cityDirectory,
        private readonly HomeAreaService $homeAreas,
    ) {}

    public function merge(City $source, City $target): void
    {
        if ($source->getKey() === $target->getKey()) {
            throw new \InvalidArgumentException('A city cannot be merged into itself.');
        }

        DB::transaction(function () use ($source, $target): void {
            // Alias spellings the target learns: the source's canonical
            // name and every geocoder variant its locations carried.
            $spellings = collect([$source->city])
                ->merge($source->locations()->distinct()->pluck('city'))
                ->push($source->slug)
                ->filter(fn ($name): bool => is_string($name) && $name !== '')
                ->unique()
                ->values();

            foreach ($spellings as $spelling) {
                $key = CityNormalizer::key($spelling);

                // Skip spellings that already resolve to the target or
                // another existing alias — first rule wins.
                if ($key === CityNormalizer::key($target->city) || $target->slug === $key) {
                    continue;
                }

                CityAlias::firstOrCreate(
                    ['normalized_key' => $key, 'city_id' => $target->getKey()],
                    ['alias' => $spelling, 'source' => 'merge'],
                );
            }

            // Absorb aliases that pointed at the source.
            CityAlias::query()->where('city_id', $source->getKey())
                ->update(['city_id' => $target->getKey()]);

            // Move the evidence: locations re-point, mass update (no
            // events). locations.city_id is written only here and by
            // CityRegistryService::linkToCity().
            //
            // Merged tombstones re-point too, so the read goes past the
            // `unmerged` global scope: a tombstone keeps its city_id and
            // locations_city_id_foreign is ON DELETE RESTRICT — one left
            // behind would fail the source city's delete below with a
            // constraint violation while nothing visible references it.
            $moved = Location::withoutGlobalScope('unmerged')
                ->where('city_id', $source->getKey())
                ->update(['city_id' => $target->getKey()]);

            // The cell cache follows the hub, so a merged spelling never
            // costs a fresh upstream lookup per cell (D359).
            CityCell::query()->where('city_id', $source->getKey())
                ->update(['city_id' => $target->getKey()]);

            // The members follow the hub — a merge never costs a member
            // their home area. Written through HomeAreaService, the only
            // writer, which also derives the moved members' hub columns
            // from the target's centroid.
            $membersMoved = $this->homeAreas->moveHub($source, $target);

            // The source row is now empty by definition — delete it.
            $source->delete();

            Log::info('city_registry.merged', [
                'source_slug' => $source->slug,
                'source_city' => $source->city,
                'target_slug' => $target->slug,
                'locations_moved' => $moved,
                'members_moved' => $membersMoved,
                'aliases_created' => $spellings->count(),
            ]);

            // Fresh state for both hub caches + the cities sitemap.
            $this->cityDirectory->forget($source->slug);
            $this->cityDirectory->forget($target->slug);
            app(SeoCacheService::class)->forgetSitemap('cities');
            app(SeoCacheService::class)->forgetIndex();
        });
    }
}
