<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\City;
use App\Services\CityRegistryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Debounced city-input suggestions (D174): guides free-text intake toward
 * existing hubs without gating it. The search is the registry's own
 * (CityRegistryService::searchByName), the one every surface that turns
 * typed text into a hub runs, so its tiers cannot drift apart:
 *
 *   1. alias rules — confirmed merges and the names OpenStreetMap has for
 *      a city ("Munchin", "München")
 *   2. normalized exact — "Muenchen" hits "München" (ue/oe/ae folding)
 *   3. trigram similarity >= 0.35 against the registry name and every
 *      language's display name — typos ("Munich"); suggestions only, the
 *      write path never auto-merges on trigram
 *
 * Hidden hubs are never suggested. Public, under the throttle:api group,
 * and registry-only: it reads the city registry and never calls the
 * geocoder (D360, D366). A hub is named in the request's language (D390).
 */
class CitiesSuggestController extends Controller
{
    /** Shorter typed text is not a suggestion request. */
    private const MIN_LENGTH = 3;

    /** How many suggestions one answer carries at most. */
    private const LIMIT = 8;

    public function __invoke(Request $request): JsonResponse
    {
        $rawQuery = $request->input('q', '');
        $query = trim(is_string($rawQuery) ? $rawQuery : '');

        if (mb_strlen($query) < self::MIN_LENGTH) {
            return response()->json(['suggestions' => []]);
        }

        $cities = app(CityRegistryService::class)->searchByName($query, self::LIMIT);

        // One query for every place count; the registry's order stays the answer's.
        /** @var array<string, int<0, max>> $counts */
        $counts = City::query()
            ->withCount('locations')
            ->whereKey($cities->modelKeys())
            ->get()
            ->mapWithKeys(fn (City $city): array => [$city->id => $city->locations_count])
            ->all();

        return response()->json([
            'suggestions' => $cities->values()->map(fn (City $city): array => [
                'city' => $city->displayName(),
                'slug' => $city->slug,
                'hub_url' => '/cities/'.$city->slug,
                'locations' => $counts[$city->id] ?? 0,
                'curated' => $city->curation_state === 'curated',
            ])->all(),
        ]);
    }
}
