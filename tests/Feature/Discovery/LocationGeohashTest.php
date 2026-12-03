<?php

namespace Tests\Feature\Discovery;

use App\Models\Location;
use App\Services\Geohash;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class LocationGeohashTest extends TestCase
{
    use DatabaseTransactions;

    // ── Auto-compute on save ───────────────────────────

    #[Test]
    public function geohash_4_is_updated_when_coordinates_change()
    {
        $location = Location::create([
            'name' => 'Berlin',
            'city' => 'Berlin',
            'latitude' => 52.5163,
            'longitude' => 13.3777,
        ]);

        $originalHash = $location->geohash_4;

        // Move to Munich
        $location->update([
            'latitude' => 48.1351,
            'longitude' => 11.5820,
        ]);

        $location->refresh();
        $munichHash = Geohash::tilePrefix(48.1351, 11.5820, 4);

        $this->assertNotEquals($originalHash, $location->geohash_4);
        $this->assertEquals($munichHash, $location->geohash_4);
    }

    // ── Tile bounds on a query ─────────────────────────

    #[Test]
    public function tile_bounds_filter_on_the_coordinate_columns_they_are_given()
    {
        $inTile = Location::factory()->create(['latitude' => 52.52, 'longitude' => 13.405]);
        Location::factory()->create(['latitude' => 52.6, 'longitude' => 13.5]);
        Location::factory()->create(['latitude' => 48.1372, 'longitude' => 11.5756]);

        $ids = Geohash::applyBounds($this->aliasedLocations(), 'u33d', 'venues.latitude', 'venues.longitude')
            ->get()
            ->modelKeys();

        $this->assertSame([$inTile->id], $ids);
    }

    #[Test]
    public function neighbourhood_bounds_cover_the_adjacent_tiles_on_the_coordinate_columns_they_are_given()
    {
        $inTile = Location::factory()->create(['latitude' => 52.52, 'longitude' => 13.405]);
        $inNorthernNeighbour = Location::factory()->create(['latitude' => 52.6, 'longitude' => 13.5]);
        Location::factory()->create(['latitude' => 48.1372, 'longitude' => 11.5756]);
        Location::factory()->create(['latitude' => null, 'longitude' => null]);

        $ids = Geohash::applyNeighbourhood($this->aliasedLocations(), 'u33d', 'venues.latitude', 'venues.longitude')
            ->get()
            ->modelKeys();

        $this->assertEqualsCanonicalizing([$inTile->id, $inNorthernNeighbour->id], $ids);
    }

    #[Test]
    public function neighbourhood_bounds_refuse_a_cell_that_is_not_a_geohash()
    {
        $this->expectException(\InvalidArgumentException::class);

        Geohash::applyNeighbourhood($this->aliasedLocations(), '', 'venues.latitude', 'venues.longitude');
    }

    /**
     * The locations table under an alias: the default locations.latitude /
     * locations.longitude columns cannot resolve here, so only the column
     * names handed to the helper can filter the query.
     */
    private function aliasedLocations(): Builder
    {
        return Location::query()
            ->from('locations as venues')
            ->select('venues.*');
    }
}
