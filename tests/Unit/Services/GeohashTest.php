<?php

namespace Tests\Unit\Services;

use App\Services\Geohash;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class GeohashTest extends TestCase
{
    // 1, 4, 8, 13, 14, 15. Known coordinate encoding — collapsed from five
    // separate city-pair tests into one dataset-driven test. Each row asserts
    // the encoded hash starts with the expected prefix and has the expected length.
    #[DataProvider('knownEncodingProvider')]
    public function test_encodes_known_coordinates_to_expected_hash(float $lat, float $lng, int $precision, string $expectedPrefix): void
    {
        $hash = Geohash::encode($lat, $lng, $precision);

        $this->assertSame($precision, strlen($hash));
        $this->assertStringStartsWith($expectedPrefix, $hash);
        $this->assertMatchesRegularExpression('/^[0-9b-hjkmnp-z]+$/', $hash);
    }

    public static function knownEncodingProvider(): array
    {
        return [
            'Berlin (default precision)' => [52.52,   13.405,  12, 'u33dc'],
            'Berlin central (5 chars)' => [52.5163, 13.3777, 5,  'u33db'],
            'origin zero-zero (5 chars)' => [0.0,     0.0,     5,  's0000'],
            'Sydney negative coords (5)' => [-33.8688, 151.2093, 5, 'r3gx2'],
            'Munich (5 chars)' => [48.1372, 11.5756,  5,  'u281z'],
            'Vienna (5 chars)' => [48.2082, 16.3738,  5,  'u2edk'],
            'Zurich (5 chars)' => [47.3769, 8.5417,   5,  'u0qjd'],
            'arguments swapped is a different cell' => [13.405, 52.52, 5, 't4mk7'],
            'equator / prime meridian' => [0.0,     0.0,     12, 's0000'],
        ];
    }

    // 2. tilePrefix precision
    public function test_tile_prefix_returns_requested_length(): void
    {
        $this->assertSame(4, strlen(Geohash::tilePrefix(52.52, 13.405, 4)));
        $this->assertSame(5, strlen(Geohash::tilePrefix(52.52, 13.405, 5)));
    }

    // 3. Determinism
    public function test_encode_is_deterministic(): void
    {
        $results = array_map(
            fn () => Geohash::encode(52.52, 13.405),
            range(1, 10),
        );
        $this->assertCount(1, array_unique($results));
    }

    // 4 & 8. Edge: equator / prime meridian (0, 0) — covered by knownEncodingProvider

    // 5. Edge: north pole
    public function test_north_pole_encodes(): void
    {
        $hash = Geohash::encode(90.0, 0.0);
        $this->assertSame(12, strlen($hash));
    }

    // 6. Edge: south pole
    public function test_south_pole_encodes(): void
    {
        $hash = Geohash::encode(-90.0, 0.0);
        $this->assertSame(12, strlen($hash));
    }

    // 7. Edge: dateline
    public function test_dateline_both_longitudes_encode(): void
    {
        $east = Geohash::encode(0.0, 180.0);
        $west = Geohash::encode(0.0, -180.0);
        $this->assertSame(12, strlen($east));
        $this->assertSame(12, strlen($west));
    }

    // 9. Precision 1 vs 12
    public function test_different_precision_produces_different_lengths(): void
    {
        $short = Geohash::encode(52.52, 13.405, 1);
        $long = Geohash::encode(52.52, 13.405, 12);
        $this->assertSame(1, strlen($short));
        $this->assertSame(12, strlen($long));
        $this->assertNotSame($short, $long);
    }

    // 10. prefixBounds roundtrip — Berlin coords inside bounds
    public function test_prefix_bounds_contains_original_coordinates(): void
    {
        $bounds = Geohash::prefixBounds('u33d');
        $this->assertGreaterThanOrEqual($bounds->minLat, 52.52);
        $this->assertLessThanOrEqual($bounds->maxLat, 52.52);
        $this->assertGreaterThanOrEqual($bounds->minLng, 13.405);
        $this->assertLessThanOrEqual($bounds->maxLng, 13.405);
    }

    // 11. prefixBounds with invalid char — partial decode still returns valid bounds
    public function test_prefix_bounds_with_invalid_char_returns_valid_bounds(): void
    {
        $bounds = Geohash::prefixBounds('u3@');
        $this->assertTrue(property_exists($bounds, 'minLat'));
        $this->assertTrue(property_exists($bounds, 'maxLat'));
        $this->assertTrue(property_exists($bounds, 'minLng'));
        $this->assertTrue(property_exists($bounds, 'maxLng'));
        // Only the valid 'u3' portion is decoded
        $validBounds = Geohash::prefixBounds('u3');
        $this->assertEquals($validBounds, $bounds);
    }

    // 12. Adjacent tiles differ at precision 5
    public function test_adjacent_coordinates_produce_different_tile_prefixes(): void
    {
        $a = Geohash::tilePrefix(52.52, 13.405, 5);
        $b = Geohash::tilePrefix(52.60, 13.405, 5);
        $this->assertNotSame($a, $b);
    }

    // 13–15. Berlin exact, zero-zero, negative coords — covered by knownEncodingProvider

    // 16. European city proximity — nearby points share longer prefixes
    #[DataProvider('europeanCityProvider')]
    public function test_nearby_cities_share_geohash_prefixes(float $lat1, float $lng1, float $lat2, float $lng2, int $sharedPrefix): void
    {
        $hash1 = Geohash::encode($lat1, $lng1, 8);
        $hash2 = Geohash::encode($lat2, $lng2, 8);

        $shared = 0;
        for ($i = 0; $i < min(strlen($hash1), strlen($hash2)); $i++) {
            if ($hash1[$i] === $hash2[$i]) {
                $shared++;
            } else {
                break;
            }
        }

        $this->assertGreaterThanOrEqual($sharedPrefix, $shared,
            "Points ({$lat1},{$lng1}) and ({$lat2},{$lng2}) should share at least {$sharedPrefix} geohash characters. Got: {$hash1} vs {$hash2}");
    }

    public static function europeanCityProvider(): array
    {
        return [
            'Berlin central vs nearby' => [52.5200, 13.4050, 52.5100, 13.3900, 4],
            'Munich vs Berlin' => [48.1351, 11.5820, 52.5200, 13.4050, 1],
            'Vienna vs Munich' => [48.2082, 16.3738, 48.1351, 11.5820, 2],
        ];
    }

    // 17. Tile prefix is start of full hash
    public function test_tile_prefix_is_start_of_full_hash(): void
    {
        $fullHash = Geohash::encode(52.5163, 13.3777, 12);
        $prefix = Geohash::tilePrefix(52.5163, 13.3777, 5);
        $this->assertEquals(substr($fullHash, 0, 5), $prefix);
    }

    // 18. Prefix bounds grows with shorter prefix
    public function test_prefix_bounds_grows_with_shorter_prefix(): void
    {
        $bounds4 = Geohash::prefixBounds(Geohash::tilePrefix(52.5163, 13.3777, 4));
        $bounds5 = Geohash::prefixBounds(Geohash::tilePrefix(52.5163, 13.3777, 5));

        $span4 = ($bounds4->maxLat - $bounds4->minLat);
        $span5 = ($bounds5->maxLat - $bounds5->minLat);

        $this->assertGreaterThan($span5, $span4, 'Shorter prefix should have larger bounds');
    }

    // ── Tile geometry: bounds, centre, neighbours ────────────────────────

    // 19. prefixBounds known value — the Berlin cell next to the encoded one
    public function test_prefix_bounds_matches_the_known_value(): void
    {
        $bounds = Geohash::prefixBounds('u33d8');

        $this->assertEqualsWithDelta(52.470703125, $bounds->minLat, 1e-9);
        $this->assertEqualsWithDelta(52.5146484375, $bounds->maxLat, 1e-9);
        $this->assertEqualsWithDelta(13.359375, $bounds->minLng, 1e-9);
        $this->assertEqualsWithDelta(13.4033203125, $bounds->maxLng, 1e-9);
    }

    // 20. cellCentre — known midpoint of the cell's bounds
    #[DataProvider('cellCentreProvider')]
    public function test_cell_centre_is_the_midpoint_of_the_cell_bounds(string $cell, float $lat, float $lng): void
    {
        $centre = Geohash::cellCentre($cell);

        $this->assertSame(['lat', 'lng'], array_keys($centre));
        $this->assertEqualsWithDelta($lat, $centre['lat'], 1e-9);
        $this->assertEqualsWithDelta($lng, $centre['lng'], 1e-9);
    }

    public static function cellCentreProvider(): array
    {
        return [
            'Berlin tile (4 chars)' => ['u33d', 52.470703125, 13.53515625],
            'Berlin cell (5 chars)' => ['u33dc', 52.53662109375, 13.42529296875],
            'Munich cell (5 chars)' => ['u281z', 48.14208984375, 11.57958984375],
            'Vienna cell (5 chars)' => ['u2edk', 48.22998046875, 16.36962890625],
        ];
    }

    // 21. cellCentre lies inside its own cell: the centre encodes back to the cell
    #[DataProvider('interiorCellProvider')]
    public function test_cell_centre_encodes_back_to_the_same_cell(string $cell): void
    {
        $centre = Geohash::cellCentre($cell);
        $bounds = Geohash::prefixBounds($cell);

        $this->assertSame($cell, Geohash::encode($centre['lat'], $centre['lng'], strlen($cell)));
        $this->assertGreaterThanOrEqual($bounds->minLat, $centre['lat']);
        $this->assertLessThanOrEqual($bounds->maxLat, $centre['lat']);
        $this->assertGreaterThanOrEqual($bounds->minLng, $centre['lng']);
        $this->assertLessThanOrEqual($bounds->maxLng, $centre['lng']);
    }

    // 22. neighbors — the eight cells around Berlin's tile, in the fixed order
    //     north-west, north, north-east, west, east, south-west, south, south-east
    public function test_neighbors_lists_the_eight_cells_around_the_berlin_tile(): void
    {
        $this->assertSame(
            ['u337', 'u33e', 'u33g', 'u336', 'u33f', 'u333', 'u339', 'u33c'],
            Geohash::neighbors('u33d'),
        );
    }

    // 23. neighbors at other lengths — odd and even lengths end on different
    //     axes, and a numeric cell must still come back as a string
    #[DataProvider('neighborsProvider')]
    public function test_neighbors_at_other_cell_lengths(string $cell, array $expected): void
    {
        $neighbors = Geohash::neighbors($cell);

        $this->assertSame($expected, $neighbors);
        $this->assertCount(8, array_unique($neighbors));
        $this->assertNotContains($cell, $neighbors);

        foreach ($neighbors as $neighbor) {
            $this->assertSame(strlen($cell), strlen($neighbor));
        }
    }

    public static function neighborsProvider(): array
    {
        return [
            'numeric cell (1 char)' => ['9', ['b', 'c', 'f', '8', 'd', '2', '3', '6']],
            'two characters' => ['u3', ['u4', 'u6', 'ud', 'u1', 'u9', 'u0', 'u2', 'u8']],
            'three characters' => ['u33', ['u38', 'u39', 'u3d', 'u32', 'u36', 'u30', 'u31', 'u34']],
            'Berlin cell (5 chars)' => ['u33dc', ['u33e0', 'u33e1', 'u33e4', 'u33db', 'u33df', 'u33d8', 'u33d9', 'u33dd']],
            'Berlin venue cell (6 chars)' => ['u33dc1', ['u33dbf', 'u33dc4', 'u33dc6', 'u33dbc', 'u33dc3', 'u33dbb', 'u33dc0', 'u33dc2']],
            'Munich cell (5 chars)' => ['u281z', ['u284n', 'u284p', 'u2860', 'u281y', 'u283b', 'u281w', 'u281x', 'u2838']],
            'Vienna cell (5 chars)' => ['u2edk', ['u2ede', 'u2eds', 'u2edt', 'u2ed7', 'u2edm', 'u2ed5', 'u2edh', 'u2edj']],
            'Zurich cell (5 chars)' => ['u0qjd', ['u0qjc', 'u0qjf', 'u0qjg', 'u0qj9', 'u0qje', 'u0qj3', 'u0qj6', 'u0qj7']],
        ];
    }

    public static function interiorCellProvider(): array
    {
        return [
            'Berlin tile' => ['u33d'],
            'Berlin cell' => ['u33dc'],
            'Berlin venue cell' => ['u33dc1'],
            'Munich cell' => ['u281z'],
            'Vienna cell' => ['u2edk'],
            'Zurich cell' => ['u0qjd'],
        ];
    }

    // 24. Symmetry — a neighbour's own neighbours include the cell
    #[DataProvider('interiorCellProvider')]
    public function test_every_neighbor_lists_the_cell_among_its_own_neighbors(string $cell): void
    {
        foreach (Geohash::neighbors($cell) as $neighbor) {
            $this->assertContains($cell, Geohash::neighbors($neighbor), "$cell is missing from the neighbours of its neighbour $neighbor");
        }
    }

    // 25. Adjacency by geometry — every neighbour's bounds touch the cell's
    //     bounds (share an edge or a corner), independent of how they are found
    #[DataProvider('interiorCellProvider')]
    public function test_every_neighbor_bounds_touch_the_cell_bounds(string $cell): void
    {
        $bounds = Geohash::prefixBounds($cell);

        foreach (Geohash::neighbors($cell) as $neighbor) {
            $neighborBounds = Geohash::prefixBounds($neighbor);

            $this->assertLessThanOrEqual($bounds->maxLat, $neighborBounds->minLat, "$neighbor lies north of a gap");
            $this->assertGreaterThanOrEqual($bounds->minLat, $neighborBounds->maxLat, "$neighbor lies south of a gap");
            $this->assertLessThanOrEqual($bounds->maxLng, $neighborBounds->minLng, "$neighbor lies east of a gap");
            $this->assertGreaterThanOrEqual($bounds->minLng, $neighborBounds->maxLng, "$neighbor lies west of a gap");
        }
    }

    // 26. neighbourhoodBounds — the tile expanded by one cell on every side
    #[DataProvider('neighbourhoodBoundsProvider')]
    public function test_neighbourhood_bounds_is_the_tile_and_its_neighbors_in_one_box(string $cell, float $minLat, float $maxLat, float $minLng, float $maxLng): void
    {
        $bounds = Geohash::neighbourhoodBounds($cell);

        $this->assertEqualsWithDelta($minLat, $bounds->minLat, 1e-9);
        $this->assertEqualsWithDelta($maxLat, $bounds->maxLat, 1e-9);
        $this->assertEqualsWithDelta($minLng, $bounds->minLng, 1e-9);
        $this->assertEqualsWithDelta($maxLng, $bounds->maxLng, 1e-9);

        foreach ([$cell, ...Geohash::neighbors($cell)] as $covered) {
            $coveredBounds = Geohash::prefixBounds($covered);

            $this->assertGreaterThanOrEqual($bounds->minLat, $coveredBounds->minLat, "$covered starts south of the box");
            $this->assertLessThanOrEqual($bounds->maxLat, $coveredBounds->maxLat, "$covered ends north of the box");
            $this->assertGreaterThanOrEqual($bounds->minLng, $coveredBounds->minLng, "$covered starts west of the box");
            $this->assertLessThanOrEqual($bounds->maxLng, $coveredBounds->maxLng, "$covered ends east of the box");
        }
    }

    public static function neighbourhoodBoundsProvider(): array
    {
        return [
            'Berlin tile (4 chars)' => ['u33d', 52.20703125, 52.734375, 13.0078125, 14.0625],
            'Berlin cell (5 chars)' => ['u33dc', 52.470703125, 52.6025390625, 13.359375, 13.4912109375],
        ];
    }

    // 27. World edge — a cell at a pole or the antimeridian has fewer
    //     neighbours: the missing ones are absent, nothing is invented
    #[DataProvider('worldEdgeProvider')]
    public function test_cells_at_the_world_edge_have_fewer_neighbors_and_never_throw(string $cell, array $expected): void
    {
        $neighbors = Geohash::neighbors($cell);

        $this->assertSame($expected, $neighbors);
        $this->assertCount(count($expected), array_unique($neighbors));
        $this->assertNotContains($cell, $neighbors);
    }

    public static function worldEdgeProvider(): array
    {
        return [
            'north pole' => ['u', ['g', 'v', 'e', 's', 't']],
            'north-east corner' => ['zzzz', ['zzzx', 'zzzw', 'zzzy']],
            'south-west corner (numeric)' => ['0', ['2', '3', '1']],
        ];
    }

    // 28. A malformed cell is refused — prefixBounds() would decode only the
    //     valid part and hand back a wider area, or (for '') the whole world
    #[DataProvider('invalidCellProvider')]
    public function test_cell_helpers_refuse_a_cell_outside_the_base32_alphabet(string $method, string $cell): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Geohash::$method($cell);
    }

    public static function invalidCellProvider(): array
    {
        $cases = [];

        foreach (['neighbors', 'cellCentre', 'neighbourhoodBounds'] as $method) {
            foreach ([
                'empty' => '',
                'stray character' => 'u3@',
                'uppercase' => 'U33d',
                'vowel outside the alphabet' => 'ua',
            ] as $label => $cell) {
                $cases["$method / $label"] = [$method, $cell];
            }
        }

        return $cases;
    }
}
