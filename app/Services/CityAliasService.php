<?php

namespace App\Services;

use App\Models\City;
use App\Models\CityAlias;
use App\Support\CityNormalizer;

/**
 * The one writer of the alias book (D174, D390): the confirmed alternative
 * spellings through which typed text finds a hub in the registry before any
 * geocoder is asked (city_aliases, read by CityRegistryService::searchByName
 * and the suggest endpoint).
 *
 * A spelling is learned under its normalised key (CityNormalizer::key). A key
 * the hub already answers to — its own name or its slug — needs no alias, and
 * a key another row already holds is left alone: first rule wins, and an
 * alias never moves from one hub to another.
 *
 * The caller says where a spelling came from. 'merge' when a hub was folded
 * into another (CityMergeService). 'canonical' when OpenStreetMap named the
 * city — its local name and its names per language, so that "München" finds a
 * hub stored as "Munich" (CityRegistryService).
 */
final class CityAliasService
{
    public const SOURCE_MERGE = 'merge';

    public const SOURCE_CANONICAL = 'canonical';

    /**
     * Learn spellings for a hub.
     *
     * @param  iterable<string>  $spellings  names as written; each is normalised here
     * @return int how many aliases were created
     */
    public function learn(City $city, iterable $spellings, string $source): int
    {
        $cityKey = $city->getKey();

        if ($cityKey === null) {
            return 0;
        }

        $ownKey = CityNormalizer::key($city->city);
        $created = 0;

        foreach ($spellings as $spelling) {
            if (trim($spelling) === '') {
                continue;
            }

            $key = CityNormalizer::key($spelling);

            if ($key === '' || $key === $ownKey || $city->slug === $key) {
                continue;
            }

            // A key any row already holds is taken — by this hub or another.
            if (CityAlias::query()->where('normalized_key', $key)->exists()) {
                continue;
            }

            CityAlias::query()->create([
                'normalized_key' => $key,
                'city_id' => $cityKey,
                'alias' => trim($spelling),
                'source' => $source,
            ]);

            $created++;
        }

        return $created;
    }
}
