<?php

namespace App\Services;

use App\Dto\BBox;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

/**
 * Geohash tile geometry: the single home of the tile math.
 *
 * Encodes base-32 geohash cells from lat/lng coordinates (tile prefixes are
 * cache keys and coarse area ids), decodes a cell back to its bounds and
 * centre, walks a cell's neighbours, and applies a tile or neighbourhood
 * bounding box to a query (INV-2 — never inline the clause elsewhere).
 */
class Geohash
{
    /**
     * Base-32 character map (RFC 4648 geohash alphabet, excluding a, i, l, o).
     */
    private const BASE32_CHARS = '0123456789bcdefghjkmnpqrstuvwxyz';

    /**
     * Bit masks for interleaving latitude and longitude bits.
     */
    private const BITS = [16, 8, 4, 2, 1];

    /**
     * Encode a latitude/longitude pair into a geohash string.
     *
     * @param  float  $lat  Latitude (-90 to 90)
     * @param  float  $lng  Longitude (-180 to 180)
     * @param  int  $precision  Number of characters in the output (default 12)
     * @return string The geohash string
     */
    public static function encode(float $lat, float $lng, int $precision = 12): string
    {
        $latRange = [-90.0, 90.0];
        $lngRange = [-180.0, 180.0];

        $geohash = '';
        $bits = 0;
        $bitCount = 0;
        $isLng = true; // interleaving: longitude first

        while (strlen($geohash) < $precision) {
            $mid = ($isLng)
                ? ($lngRange[0] + $lngRange[1]) / 2
                : ($latRange[0] + $latRange[1]) / 2;

            if ($isLng) {
                if ($lng >= $mid) {
                    $bits |= self::BITS[$bitCount];
                    $lngRange[0] = $mid;
                } else {
                    $lngRange[1] = $mid;
                }
            } else {
                if ($lat >= $mid) {
                    $bits |= self::BITS[$bitCount];
                    $latRange[0] = $mid;
                } else {
                    $latRange[1] = $mid;
                }
            }

            $isLng = ! $isLng;

            if ($bitCount < 4) {
                $bitCount++;
            } else {
                $geohash .= self::BASE32_CHARS[$bits];
                $bits = 0;
                $bitCount = 0;
            }
        }

        return $geohash;
    }

    /**
     * Generate a geohash tile prefix suitable for caching.
     *
     * Longer prefixes = smaller geographic area = more granular caching.
     * Tile sizes measured at Berlin's latitude (north-south × east-west):
     *   4 chars ≈ 19.6km × 23.8km (good for city-level caching)
     *   5 chars ≈ 4.9km × 3.0km (good for neighborhood-level)
     *   6 chars ≈ 0.6km × 0.7km (good for venue-level)
     *
     * @param  float  $lat  Latitude
     * @param  float  $lng  Longitude
     * @param  int  $prefixLength  Number of characters to use as prefix (default 5)
     * @return string The geohash prefix
     */
    public static function tilePrefix(float $lat, float $lng, int $prefixLength = 5): string
    {
        return substr(self::encode($lat, $lng, max($prefixLength, 12)), 0, $prefixLength);
    }

    /**
     * Calculate the approximate bounding box for a geohash prefix.
     *
     * Useful for understanding the coverage area of a cached tile.
     *
     * @param  string  $prefix  Geohash prefix
     */
    public static function prefixBounds(string $prefix): BBox
    {
        // Decode by reconstructing the ranges
        $latRange = [-90.0, 90.0];
        $lngRange = [-180.0, 180.0];
        $isLng = true;

        for ($i = 0; $i < strlen($prefix); $i++) {
            $charIndex = strpos(self::BASE32_CHARS, $prefix[$i]);
            if ($charIndex === false) {
                break;
            }

            for ($b = 0; $b < 5; $b++) {
                $bit = ($charIndex & self::BITS[$b]) !== 0;
                $mid = ($isLng)
                    ? ($lngRange[0] + $lngRange[1]) / 2
                    : ($latRange[0] + $latRange[1]) / 2;

                if ($isLng) {
                    if ($bit) {
                        $lngRange[0] = $mid;
                    } else {
                        $lngRange[1] = $mid;
                    }
                } else {
                    if ($bit) {
                        $latRange[0] = $mid;
                    } else {
                        $latRange[1] = $mid;
                    }
                }

                $isLng = ! $isLng;
            }
        }

        return new BBox(
            minLat: $latRange[0],
            maxLat: $latRange[1],
            minLng: $lngRange[0],
            maxLng: $lngRange[1],
        );
    }

    /**
     * The centre of a cell: the midpoint of its bounds.
     *
     * Coarse by construction — a cell centre identifies a neighbourhood,
     * never a person — which is what makes it safe to send to a geocoder.
     *
     * @return array{lat: float, lng: float}
     *
     * @throws InvalidArgumentException When the cell is empty or holds a character outside the base-32 alphabet
     */
    public static function cellCentre(string $cell): array
    {
        self::assertValidCell($cell);

        $bounds = self::prefixBounds($cell);

        return [
            'lat' => $bounds->centerLat(),
            'lng' => $bounds->centerLng(),
        ];
    }

    /**
     * The cells adjacent to a cell, all of the same length, in a fixed
     * order: north-west, north, north-east, west, east, south-west, south,
     * south-east.
     *
     * Each neighbour is found by stepping one cell height or width from the
     * cell's centre and encoding that point at the cell's length. A cell
     * that touches a pole or the antimeridian has fewer neighbours: the
     * missing ones are absent (never a wrapped or invented cell) and the
     * result never carries a duplicate.
     *
     * @return array<int, string>
     *
     * @throws InvalidArgumentException When the cell is empty or holds a character outside the base-32 alphabet
     */
    public static function neighbors(string $cell): array
    {
        self::assertValidCell($cell);

        $bounds = self::prefixBounds($cell);
        $latStep = $bounds->latRange();
        $lngStep = $bounds->lngRange();
        $centerLat = $bounds->centerLat();
        $centerLng = $bounds->centerLng();
        $length = strlen($cell);

        $neighbors = [];

        foreach ([1, 0, -1] as $dLat) {
            foreach ([-1, 0, 1] as $dLng) {
                if ($dLat === 0 && $dLng === 0) {
                    continue;
                }

                $candidate = self::encode(
                    $centerLat + $dLat * $latStep,
                    $centerLng + $dLng * $lngStep,
                    $length,
                );

                if ($candidate !== $cell) {
                    // The candidate is the value, not the key: a numeric cell
                    // such as "9" would otherwise come back as an int.
                    $neighbors[$candidate] = $candidate;
                }
            }
        }

        return array_values($neighbors);
    }

    /**
     * One bounding box that covers a cell together with all of its
     * neighbours.
     *
     * @throws InvalidArgumentException When the cell is empty or holds a character outside the base-32 alphabet
     */
    public static function neighbourhoodBounds(string $cell): BBox
    {
        $bounds = self::prefixBounds($cell);
        $minLat = $bounds->minLat;
        $maxLat = $bounds->maxLat;
        $minLng = $bounds->minLng;
        $maxLng = $bounds->maxLng;

        foreach (self::neighbors($cell) as $neighbor) {
            $neighborBounds = self::prefixBounds($neighbor);

            $minLat = min($minLat, $neighborBounds->minLat);
            $maxLat = max($maxLat, $neighborBounds->maxLat);
            $minLng = min($minLng, $neighborBounds->minLng);
            $maxLng = max($maxLng, $neighborBounds->maxLng);
        }

        return new BBox(
            minLat: $minLat,
            maxLat: $maxLat,
            minLng: $minLng,
            maxLng: $maxLng,
        );
    }

    /**
     * Apply the geohash tile bounding-box constraint — the tile alone — to a
     * query that joins `locations` and filters on locations.latitude /
     * locations.longitude.
     *
     * The nearby-* queries (scopeNearbyOpen, the dashboard computers) widen
     * this to the tile's neighbourhood through {@see applyNeighbourhood()}
     * (D361); both share one clause so the tile math exists exactly once.
     * Never inline the four where clauses — a second copy drifts silently
     * from the tile geometry.
     *
     * $latColumn and $lngColumn name the columns that hold the coordinates.
     * They default to the joined venue's; a query that filters on another
     * table's coordinates (a member's home position, for instance) passes
     * those column names and still gets its tile clause from here.
     *
     * The radius counterpart is ProximityQuery::applyBoundingBox(): a box
     * derived from a center and a radius rather than from a tile.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     *
     * @throws InvalidArgumentException When the cell is empty or holds a character outside the base-32 alphabet
     */
    public static function applyBounds(
        Builder $query,
        string $geohash4,
        string $latColumn = 'locations.latitude',
        string $lngColumn = 'locations.longitude',
    ): Builder {
        self::assertValidCell($geohash4);

        return self::applyBox($query, self::prefixBounds($geohash4), $latColumn, $lngColumn);
    }

    /**
     * Apply the bounding box of a tile's whole neighbourhood — the tile and
     * its eight neighbours — with the same null guards and where-clause
     * shape as applyBounds().
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     *
     * @throws InvalidArgumentException When the cell is empty or holds a character outside the base-32 alphabet
     */
    public static function applyNeighbourhood(
        Builder $query,
        string $geohash4,
        string $latColumn = 'locations.latitude',
        string $lngColumn = 'locations.longitude',
    ): Builder {
        return self::applyBox($query, self::neighbourhoodBounds($geohash4), $latColumn, $lngColumn);
    }

    /**
     * Whether a value is a cell of exactly the given length: only base-32
     * characters (no a, i, l, o), lower case, and nothing else — not even a
     * trailing newline. PCRE's `$` also matches just before a final newline,
     * so the pattern is anchored with `D`; a bare `$` admits "u33d9\n" (MEM2081).
     *
     * Every value a browser sends as a cell goes through here before it is
     * looked up, stored, or turned into a centre.
     *
     * @param  int<1, max>  $length
     */
    public static function isValidCell(string $cell, int $length = 5): bool
    {
        return preg_match(self::cellPattern($length), $cell) === 1;
    }

    /**
     * @param  positive-int  $length
     */
    private static function cellPattern(int $length): string
    {
        return '/^[0-9bcdefghjkmnpqrstuvwxyz]{'.$length.'}$/D';
    }

    /**
     * Reject any cell that is not a non-empty lowercase base-32 string.
     *
     * prefixBounds() tolerates a stray character and decodes the valid part;
     * the neighbour helpers may not, because a cell whose length and bounds
     * disagree yields cells that are not adjacent — and an empty cell would
     * widen a query to the whole world.
     *
     * @throws InvalidArgumentException
     */
    private static function assertValidCell(string $cell): void
    {
        if (preg_match('/^[0-9bcdefghjkmnpqrstuvwxyz]+$/D', $cell) !== 1) {
            throw new InvalidArgumentException('A geohash cell must be a non-empty string of base-32 characters.');
        }
    }

    /**
     * The one bbox clause: null guards on both columns, then a BETWEEN on
     * each. Shared by applyBounds() and applyNeighbourhood().
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private static function applyBox(Builder $query, BBox $bounds, string $latColumn, string $lngColumn): Builder
    {
        return $query
            ->whereNotNull($latColumn)
            ->whereNotNull($lngColumn)
            ->whereBetween($latColumn, [$bounds->minLat, $bounds->maxLat])
            ->whereBetween($lngColumn, [$bounds->minLng, $bounds->maxLng]);
    }
}
