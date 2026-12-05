<?php

namespace App\Dto;

use App\Enums\HomeAreaPrecision;
use App\Models\City;
use App\Models\User;

/**
 * A member's home area (D351, D352): the city hub they belong to and,
 * at neighborhood precision, the geohash-5 cell they refined it to.
 *
 * Built from the user row by {@see User::homeArea()} and
 * returned by every write of HomeAreaService. It carries data only — the
 * city's registry name, the district as Nominatim spelled it, never a
 * translated string: a view translates, this object does not.
 *
 * Coordinates are exactly what is stored: the hub's centroid or the centre
 * of the cell, at the column's seven decimals. Both are null while the hub
 * carries no centroid.
 */
final class HomeArea
{
    public function __construct(
        public readonly City $city,
        public readonly HomeAreaPrecision $precision,
        public readonly ?float $latitude,
        public readonly ?float $longitude,
        /** The 4-character tile of the coordinates — the key of every tile query on members. Null without coordinates. */
        public readonly ?string $geohash4,
        /** The 5-character cell at neighborhood precision; at hub precision the cell the centroid lies in. Null without coordinates. */
        public readonly ?string $geohash5,
        public readonly ?string $district,
        public readonly ?string $source,
    ) {}

    public function isNeighborhood(): bool
    {
        return $this->precision === HomeAreaPrecision::Neighborhood;
    }

    /**
     * The hub's name in the reader's language — what OpenStreetMap calls
     * the city in that locale — or the registry name when the hub has none
     * (D390). Resolved on every call, so the DTO is never cached.
     */
    public function cityName(): string
    {
        return $this->city->displayName();
    }

    /**
     * The district's name as Nominatim returned it, or null at hub
     * precision and when the lookup found none.
     */
    public function districtName(): ?string
    {
        return $this->district;
    }
}
