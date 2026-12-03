<?php

namespace App\Services;

use App\Dto\VenueSearchResult;
use App\Enums\VenueType;
use App\Models\Location;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Venue search for the pickers: the places a host may reuse (M086/S05, D358).
 *
 * A search returns, in one list:
 *  - every verified place;
 *  - a suggested place — unverified, entered by a host — once at least two
 *    distinct owners have used it for a game, a campaign or an organizer
 *    event (R122): the owners of every game and every campaign and the
 *    organizer of every event that references the row are counted together;
 *  - the searching host's own suggested places: the rows their games,
 *    campaigns or events use.
 *
 * A suggested place nobody uses, or that only one other host uses, stays
 * invisible. A merged tombstone never appears, whatever its verification
 * state: it resolves to its surviving venue, and that one is listed instead.
 * {@see findVenue()} applies the same rule to one row, so a host can only
 * choose a place a search would have shown them.
 *
 * With coordinates, the results are the places within the radius ordered by
 * Haversine distance; the places without coordinates (the typed-text
 * fallback) follow alphabetically while there is room. Without coordinates
 * everything is alphabetical. The text matches the name, the address and the
 * city.
 */
class VenueSearchService
{
    /**
     * Search the places a host may reuse near a point, optionally filtered by text query.
     *
     * @param  User|null  $host  the member searching, whose own suggested places are included; null for a guest
     * @return Collection<int, VenueSearchResult>
     */
    public function search(
        ?float $lat = null,
        ?float $lng = null,
        ?string $query = null,
        ?string $venueType = null,
        float $radiusKm = 50,
        int $limit = 20,
        ?User $host = null,
    ): Collection {
        [$reusableSql, $reusableBindings] = self::reusablePredicate($host);

        $qb = Location::query()->whereRaw($reusableSql, $reusableBindings);

        // Text search on name, city and address
        if ($query !== null && trim($query) !== '') {
            $escaped = $this->escapeLikePattern($query);
            $qb->where(function ($q) use ($escaped) {
                $q->where('name', 'ILIKE', "%{$escaped}%")
                    ->orWhere('city', 'ILIKE', "%{$escaped}%")
                    ->orWhere('address', 'ILIKE', "%{$escaped}%");
            });
        }

        // Venue type filter
        if ($venueType !== null && VenueType::tryFrom($venueType) !== null) {
            $qb->where('venue_type', $venueType);
        }

        // No coordinates: alphabetical fallback, with or without coordinates on the row
        if ($lat === null || $lng === null) {
            return $qb->orderBy('name')
                ->limit($limit)
                ->get()
                ->map(fn (Location $loc) => $this->formatResult($loc, null));
        }

        // Proximity ordering with Haversine (subquery pattern for PostgreSQL)
        $bounds = app(ProximityQuery::class)->boundingBox($lat, $lng, $radiusKm);
        /** @var literal-string $distSql */
        [$distSql, $distBindings] = ProximityQuery::haversineSelectExpression(
            'locations.latitude', 'locations.longitude', $lat, $lng,
        );

        // Inner query: compute distance and filter by bounding box. A raw query
        // has no global scope, so tombstones are excluded here by hand.
        $innerQuery = ProximityQuery::applyBoundingBox(
            DB::table('locations')
                ->selectRaw("locations.id, locations.name, locations.city, locations.address, locations.venue_type, {$distSql} AS distance_km", $distBindings)
                ->whereNull('locations.merged_into_id')
                ->whereRaw($reusableSql, $reusableBindings),
            $bounds,
        );

        if ($query !== null && trim($query) !== '') {
            $escaped = $this->escapeLikePattern($query);
            $innerQuery->where(function ($q) use ($escaped) {
                $q->where('name', 'ILIKE', "%{$escaped}%")
                    ->orWhere('city', 'ILIKE', "%{$escaped}%")
                    ->orWhere('address', 'ILIKE', "%{$escaped}%");
            });
        }

        if ($venueType !== null && VenueType::tryFrom($venueType) !== null) {
            $innerQuery->where('venue_type', $venueType);
        }

        // Outer query: filter by exact radius using the computed distance
        /** @var literal-string $subSql */
        $subSql = "({$innerQuery->toSql()}) AS proxied";

        /** @var Collection<int, VenueSearchResult> $nearby */
        $nearby = DB::table(DB::raw($subSql))
            ->mergeBindings($innerQuery)
            ->where('distance_km', '<=', $radiusKm)
            ->orderBy('distance_km')
            ->limit($limit)
            ->get()
            ->map(fn (object $row) => $this->resultFromRow($row));

        return $this->appendPlacesWithoutCoordinates($nearby, $qb, $limit);
    }

    /**
     * Get a single place by ID: the row when it is one the host may reuse — a
     * verified place, or a suggested place under the rule above. Anything
     * else, a tombstone included, resolves to nothing.
     */
    public function findVenue(string $id, ?User $host = null): ?Location
    {
        [$reusableSql, $reusableBindings] = self::reusablePredicate($host);

        return Location::query()
            ->whereKey($id)
            ->whereRaw($reusableSql, $reusableBindings)
            ->first();
    }

    /**
     * The places without coordinates (the typed-text fallback) after the
     * nearby ones, alphabetically, while the limit leaves room. They cannot
     * carry a distance, so they never displace a place that has one.
     *
     * @param  Collection<int, VenueSearchResult>  $nearby
     * @param  Builder<Location>  $candidates  the reusable places with the text and type filters applied
     * @return Collection<int, VenueSearchResult>
     */
    private function appendPlacesWithoutCoordinates(Collection $nearby, Builder $candidates, int $limit): Collection
    {
        $room = $limit - $nearby->count();

        if ($room <= 0) {
            return $nearby;
        }

        return $nearby->concat(
            (clone $candidates)
                ->where(fn (Builder $q) => $q->whereNull('latitude')->orWhereNull('longitude'))
                ->orderBy('name')
                ->limit($room)
                ->get()
                ->map(fn (Location $loc) => $this->formatResult($loc, null)),
        )->values();
    }

    /**
     * The rule of the class as one SQL predicate over `locations`, written
     * for both the Eloquent query and the raw proximity subquery — which is
     * why it is SQL and not a scope.
     *
     * @return array{0: literal-string, 1: list<string>}
     */
    private static function reusablePredicate(?User $host): array
    {
        $sql = '(locations.is_verified = true'
            .' or (select count(distinct venue_owners.owner_id) from ('
            .'select owner_id from games where games.location_id = locations.id'
            .' union select owner_id from campaigns where campaigns.location_id = locations.id'
            .' union select organizer_id from events where events.location_id = locations.id'
            .') as venue_owners) >= 2';

        $bindings = [];

        if ($host !== null) {
            $hostId = to_string_id($host->getKey());
            $sql .= ' or exists (select 1 from games where games.location_id = locations.id and games.owner_id = ?)'
                .' or exists (select 1 from campaigns where campaigns.location_id = locations.id and campaigns.owner_id = ?)'
                .' or exists (select 1 from events where events.location_id = locations.id and events.organizer_id = ?)';
            $bindings = [$hostId, $hostId, $hostId];
        }

        return [$sql.')', $bindings];
    }

    private function formatResult(Location $loc, ?float $distanceKm): VenueSearchResult
    {
        return new VenueSearchResult(
            id: $loc->id,
            name: $loc->name,
            city: $loc->city,
            address: $loc->address,
            venueType: $loc->venue_type?->value,
            distanceKm: $distanceKm,
        );
    }

    /**
     * Hydrate a VenueSearchResult from a raw proximity-query row.
     *
     * The row comes from a selectRaw() Haversine subquery, so its columns
     * are untyped (mixed). We narrow each field explicitly: id/name are
     * NOT NULL columns, the rest are nullable text plus the computed float.
     */
    private function resultFromRow(object $row): VenueSearchResult
    {
        /** @var object{id: mixed, name: mixed, city: mixed, address: mixed, venue_type: mixed, distance_km: mixed} $row */
        return new VenueSearchResult(
            id: is_string($row->id) ? $row->id : '',
            name: is_string($row->name) ? $row->name : '',
            city: is_string($row->city) ? $row->city : null,
            address: is_string($row->address) ? $row->address : null,
            venueType: is_string($row->venue_type) ? $row->venue_type : null,
            distanceKm: is_numeric($row->distance_km) ? round((float) $row->distance_km, 1) : null,
        );
    }

    /**
     * Escape special LIKE wildcard characters in user input.
     *
     * Prevents % and _ in user queries from being interpreted as SQL wildcards.
     */
    private function escapeLikePattern(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
