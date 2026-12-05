<?php

namespace App\Services;

use App\Models\City;
use App\Models\CityAlias;
use App\Models\CityCell;
use App\Models\Location;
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
            // name, every geocoder variant its locations carried, its slug
            // and its names per language. Keys that already resolve to the
            // target or to another hub are skipped there — first rule wins.
            $spellings = collect([$source->city])
                ->merge($source->locations()->distinct()->pluck('city'))
                ->push($source->slug)
                ->merge(array_values($source->displayNames()))
                ->filter(fn ($name): bool => is_string($name) && $name !== '')
                ->unique()
                ->values();

            $aliasesCreated = app(CityAliasService::class)
                ->learn($target, $spellings->all(), CityAliasService::SOURCE_MERGE);

            // A language the target had no name for takes the source's. Read
            // the row fresh and save only that column: the caller's instance
            // may be stale, and nothing else of the target changes here.
            $freshTarget = $target->fresh();

            if ($freshTarget !== null) {
                $targetNames = $freshTarget->displayNames();

                foreach ($source->displayNames() as $locale => $name) {
                    if (! isset($targetNames[$locale])) {
                        $freshTarget->setTranslation('display_name', $locale, $name);
                    }
                }

                if ($freshTarget->isDirty('display_name')) {
                    $freshTarget->save();
                }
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
                'aliases_created' => $aliasesCreated,
            ]);

            // Fresh state for both hub caches + the cities sitemap.
            $this->cityDirectory->forget($source->slug);
            $this->cityDirectory->forget($target->slug);
            app(SeoCacheService::class)->forgetSitemap('cities');
            app(SeoCacheService::class)->forgetIndex();
        });
    }
}
