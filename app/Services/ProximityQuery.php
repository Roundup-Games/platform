<?php

namespace App\Services;

use App\Dto\BBox;
use App\Dto\ProximityResult;
use App\Models\Game;
use App\Models\Location;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Proximity query builder with bounding box pre-filter and Haversine sort.
 *
 * Provides two main operations:
 * 1. nearby() — Find games near a point, sorted by distance.
 * 2. hubs() — Find locations with active session counts, cached by geohash tile.
 *
 * Architecture:
 *   - Bounding box pre-filter uses composite (lat, lng) B-tree index for fast row elimination.
 *     The radius box is applied in exactly one place — applyBoundingBox() — which the
 *     hub query here and the venue-search and discovery proximity paths compose (INV-2).
 *   - Haversine formula applied via subquery for precise distance computation.
 *   - Hub results cached per geohash tile prefix (default 15min TTL).
 */
class ProximityQuery
{
    /**
     * Apply a radius-derived bounding box to a query — the radius counterpart
     * of Geohash::applyBounds(): where the tile box comes from a geohash
     * prefix, this one comes from a center and a radius ({@see boundingBox()}).
     *
     * The single home of that clause (INV-2): the hub query in this class,
     * venue search and the discovery proximity subquery compose it, so the
     * four where clauses exist exactly once. As with the tile box, both
     * columns are required to be non-null first.
     *
     * @template TQuery of \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function applyBoundingBox(Builder|QueryBuilder $query, BBox $bounds, string $latColumn = 'latitude', string $lngColumn = 'longitude'): Builder|QueryBuilder
    {
        // Applied in place: both builders return $this from every clause, so the
        // caller's builder type flows through unchanged.
        $query
            ->whereNotNull($latColumn)
            ->whereNotNull($lngColumn)
            ->whereBetween($latColumn, [$bounds->minLat, $bounds->maxLat])
            ->whereBetween($lngColumn, [$bounds->minLng, $bounds->maxLng]);

        return $query;
    }

    /**
     * Earth radius in kilometers for Haversine calculations.
     */
    private const EARTH_RADIUS_KM = 6371;

    /**
     * Default geohash prefix length for hub caching (≈2.4km × 4.9km tiles).
     */

    /**
     * Default cache TTL for hub results in seconds (15 minutes).
     */

    /**
     * Map of entity types to their model classes and location relationship names.
     */
    private const ENTITY_MAP = [
        'game' => [
            'model' => Game::class,
            'relationship' => 'linkedLocation',
            'status_scope' => 'scheduled',
        ],
    ];

    /**
     * Build the Haversine distance SQL expression.
     *
     * Thin delegator over {@see haversineSelectExpression()} so the Haversine
     * formula lives in exactly one place in this class.
     *
     * @return list{string, list<int|float>}
     */
    private function haversineSql(string $latCol, string $lngCol, float $centerLat, float $centerLng): array
    {
        return self::haversineSelectExpression($latCol, $lngCol, $centerLat, $centerLng);
    }

    /**
     * The canonical Haversine distance SQL fragment for select-side distance.
     *
     * Returns [sql, bindings] where sql contains four parameter placeholders,
     * suitable for `selectRaw("locations.*, {$sql} AS distance_km", $bindings)`.
     *
     * This is the single source for the Haversine expression across the
     * codebase. Proximity queries (this class) and proximity-ordered public
     * listings (e.g. the venue directory) resolve distance through here rather
     * than each re-declaring the formula. VenueSearchService delegates here too.
     *
     * @param  string  $latCol  Qualified latitude column, e.g. 'locations.latitude'.
     * @param  string  $lngCol  Qualified longitude column, e.g. 'locations.longitude'.
     * @return list{string, list<int|float>}
     */
    public static function haversineSelectExpression(string $latCol, string $lngCol, float $centerLat, float $centerLng): array
    {
        $sql = "(? * 2 * ASIN(SQRT(
            POWER(SIN(RADIANS({$latCol} - ?) / 2), 2) +
            COS(RADIANS(?)) * COS(RADIANS({$latCol})) *
            POWER(SIN(RADIANS({$lngCol} - ?) / 2), 2)
        )))";

        return [$sql, [self::EARTH_RADIUS_KM, $centerLat, $centerLat, $centerLng]];
    }

    /**
     * Sort an Eloquent query by its Haversine distance from an origin, nearest first.
     *
     * Publishes the distance as the `distance_km` column — the alias nearby()
     * and the venue directory already use — and orders by it, so a limit
     * applied afterwards keeps the nearest rows instead of an arbitrary cut of
     * a wider box. Rows that tie on distance (several games at one venue) fall
     * back to $tieBreaker, so the cut is the same from one run to the next.
     *
     * The expression runs on every row the query returns, so the query must
     * bound its rows first — a tile's neighbourhood or a radius box — never a
     * bare table.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @param  string  $latColumn  Qualified latitude column, e.g. 'locations.latitude'.
     * @param  string  $lngColumn  Qualified longitude column, e.g. 'locations.longitude'.
     * @param  array{lat: float, lng: float}|null  $origin  The point the distances run from; null leaves the query untouched.
     * @param  string  $tieBreaker  Qualified unique column, e.g. 'games.id'.
     * @return Builder<TModel>
     */
    public static function orderByDistance(Builder $query, string $latColumn, string $lngColumn, ?array $origin, string $tieBreaker): Builder
    {
        if ($origin === null) {
            return $query;
        }

        [$sql, $bindings] = self::haversineSelectExpression($latColumn, $lngColumn, $origin['lat'], $origin['lng']);

        /** @var literal-string $rawSql */
        $rawSql = "{$sql} AS distance_km";

        return $query
            ->selectRaw($rawSql, $bindings)
            ->orderBy('distance_km')
            ->orderBy($tieBreaker);
    }

    /**
     * Find entities near a given point within a radius, sorted by distance.
     *
     * Uses a two-phase approach:
     * 1. Bounding box pre-filter using the composite (lat, lng) index.
     * 2. Haversine distance calculation via subquery, filtering by exact radius.
     *
     * Uses a subquery wrapper (not HAVING) for clean distance filtering.
     *
     * @param  float  $lat  Center latitude
     * @param  float  $lng  Center longitude
     * @param  float  $radiusKm  Search radius in kilometers (default 50)
     * @param  string  $entityType  'game'
     * @param  array{limit?: int, status_filter?: bool, visibility?: string|list<string>, with?: list<string>}  $options  Additional options: limit, status_filter, with
     * @param  array<string, mixed>  $options
     */
    public function nearby(float $lat, float $lng, float $radiusKm = 50, string $entityType = 'game', array $options = []): Collection // @phpstan-ignore missingType.generics
    {
        $startTime = microtime(true);

        /** @var array{model: class-string<Model>, relationship: string, status_scope?: string}|null $config */
        $config = self::ENTITY_MAP[$entityType] ?? null;
        if ($config === null) {
            return collect();
        }

        $model = $config['model'];
        $relationship = $config['relationship'];
        $limit = is_int($options['limit'] ?? null) ? $options['limit'] : 50;

        // Calculate bounding box from center point and radius
        $bounds = $this->boundingBox($lat, $lng, $radiusKm);

        $table = (new $model)->getTable();
        /** @var literal-string $distSql */
        [$distSql, $distBindings] = $this->haversineSql('locations.latitude', 'locations.longitude', $lat, $lng);

        // Inner query: join with locations, compute distance, bounding box filter
        $innerQuery = self::applyBoundingBox(
            DB::table("{$table}")
                ->select("{$table}.*")
                ->selectRaw("{$distSql} AS distance_km", $distBindings)
                ->join('locations', "{$table}.location_id", '=', 'locations.id'),
            $bounds,
            'locations.latitude',
            'locations.longitude',
        );

        // Apply status scope if defined for this entity type
        if (isset($config['status_scope']) && ($options['status_filter'] ?? true) === true) {
            $innerQuery->where("{$table}.status", $config['status_scope']);
        }

        // Apply visibility filter at SQL level when specified
        if (isset($options['visibility'])) {
            $visibilities = is_array($options['visibility']) ? $options['visibility'] : [$options['visibility']];
            $innerQuery->whereIn("{$table}.visibility", $visibilities);
        }

        // Outer query: filter by exact radius using WHERE (not HAVING)
        /** @var literal-string $subSql */
        $subSql = "({$innerQuery->toSql()}) AS proxied";
        $results = DB::table(DB::raw($subSql))
            ->mergeBindings($innerQuery)
            ->where('distance_km', '<=', $radiusKm)
            ->orderBy('distance_km')
            ->limit($limit)
            ->get();

        // Log slow proximity queries (>100ms default; config-driven so tests
        // and tuned environments can move the bar — wall-clock thresholds are
        // CPU-starvation sensitive under the parallel suite).
        $durationMs = (microtime(true) - $startTime) * 1000;
        $slowMs = config('services.proximity.slow_ms', 100);
        if ($durationMs > (is_numeric($slowMs) ? (float) $slowMs : 100.0)) {
            Log::info('Proximity query slow', [
                'entity_type' => $entityType,
                'radius_km' => $radiusKm,
                'result_count' => $results->count(),
                'duration_ms' => round($durationMs, 2),
                'lat' => $lat,
                'lng' => $lng,
            ]);
        }

        // Hydrate models and attach computed distance. loadMissing the
        // location relationship once for the whole hydrate batch — the map
        // below reads $entity->$relationship per row (an N+1 otherwise).
        $modelInstances = $model::hydrate($results->toArray());
        $modelInstances->loadMissing($relationship);
        $distanceMap = $results->pluck('distance_km', 'id');

        return $modelInstances->map(function ($entity) use ($distanceMap, $relationship) {
            $distanceRaw = $distanceMap[$entity->getKey()] ?? 0;
            $distance = is_numeric($distanceRaw) ? (float) $distanceRaw : 0;
            $location = $relationship === 'linkedLocation'
                ? $entity->getRelationValue('linkedLocation')
                : throw new \InvalidArgumentException("Unknown location relationship [{$relationship}].");

            return new ProximityResult(
                entity: $entity,
                location: $location instanceof Location ? $location : new Location,
                distanceKm: round($distance, 2),
            );
        });
    }

    /**
     * Calculate a bounding box around a center point for fast pre-filtering.
     *
     * Uses a spherical approximation to convert radius to lat/lng offsets.
     * The bounding box is intentionally slightly larger than the exact circle
     * to ensure all candidates are captured (Haversine filters to exact radius).
     *
     * @param  float  $lat  Center latitude
     * @param  float  $lng  Center longitude
     * @param  float  $radiusKm  Radius in kilometers
     */
    /**
     * Group nearby game results by campaign, keeping each campaign's NEAREST session.
     *
     * A campaign spreads its sessions across Game rows that may sit at several
     * locations; discovery and the nearby-sessions widget both want the closest
     * session per campaign. Centralised here — the owner of {@see ProximityResult}
     * — so the two former inline copies (DiscoveryQueryService and NearbySessions)
     * cannot drift apart again. Both copies misused sortBy() with a two-argument
     * comparator (Laravel's sortBy takes a single-argument key extractor): the
     * second arg was unbound, the comparator evaluated to 0 for every item, and a
     * stable sort preserved insertion order — so each campaign resolved to an
     * ARBITRARY session instead of the nearest, surfacing a wrong distance to
     * users (and, in DiscoveryQueryService, the property_exists() sibling silently
     * dropped every campaign).
     *
     * Campaign-session detection uses getAttribute() (Eloquent columns live in
     * $attributes, not as real properties); standalone games (null campaign_id)
     * are excluded.
     *
     * @param  Collection<int, mixed>  $gameResults  ProximityResult<Game> items from {@see nearby()}
     * @return Collection<string, ProximityResult<Game>> Each campaign_id mapped to its nearest session
     */
    public function nearestSessionByCampaign(Collection $gameResults): Collection
    {
        // Collection::filter() cannot narrow TValue through the predicate, so the
        // narrowed type is asserted once for the loop below. The instanceof
        // guards are load-bearing at runtime: callers may pass mixed input.
        /** @var Collection<int, ProximityResult<Game>> $campaignSessions */
        $campaignSessions = $gameResults->filter(fn (mixed $r): bool => $r instanceof ProximityResult
            && $r->entity instanceof Game
            && $r->entity->getAttribute('campaign_id') !== null);

        // Keep each campaign's nearest (lowest-distance) session. A plain loop is
        // both PHPStan-clean (avoids the mixed-narrowing friction of the
        // groupBy/sortBy chain) and O(n) — no per-group sort — for what is a
        // minimum-distance reduction.
        /** @var array<string, ProximityResult<Game>> $nearest */
        $nearest = [];
        foreach ($campaignSessions as $result) {
            $campaignId = $result->entity->getAttribute('campaign_id');
            if (! is_string($campaignId)) {
                continue;
            }
            $current = $nearest[$campaignId] ?? null;
            if ($current === null || $result->distanceKm < $current->distanceKm) {
                $nearest[$campaignId] = $result;
            }
        }

        return new Collection($nearest);
    }

    public function boundingBox(float $lat, float $lng, float $radiusKm): BBox
    {
        $angularRadius = $radiusKm / self::EARTH_RADIUS_KM;

        $minLat = $lat - rad2deg($angularRadius);
        $maxLat = $lat + rad2deg($angularRadius);

        // Longitude offset shrinks at higher latitudes
        $latRad = deg2rad($lat);
        $lngOffset = rad2deg($angularRadius / cos($latRad));

        $minLng = $lng - $lngOffset;
        $maxLng = $lng + $lngOffset;

        return new BBox(
            minLat: max(-90, $minLat),
            maxLat: min(90, $maxLat),
            minLng: $minLng,
            maxLng: $maxLng,
        );
    }

    /**
     * Calculate the Haversine distance between two points in kilometers.
     *
     * Public static helper for use outside the query builder context.
     *
     * @param  float  $lat1  Point 1 latitude
     * @param  float  $lng1  Point 1 longitude
     * @param  float  $lat2  Point 2 latitude
     * @param  float  $lng2  Point 2 longitude
     * @return float Distance in kilometers, rounded to 2 decimal places
     */
    public static function haversineDistance(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);

        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2))
            * sin($dLng / 2) ** 2;

        $c = 2 * asin(sqrt($a));

        return round(self::EARTH_RADIUS_KM * $c, 2);
    }
}
