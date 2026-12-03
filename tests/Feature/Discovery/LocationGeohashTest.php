<?php

namespace Tests\Feature\Discovery;

use App\Enums\GameStatus;
use App\Models\Game;
use App\Models\Location;
use App\Services\Geohash;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\DataProvider;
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

    /** @return array<string, array{string}> */
    public static function cellsThatAreNotAGeohash(): array
    {
        // An empty cell decodes to the whole world; a stray character is
        // silently dropped by the tolerant prefix decoder — neither is a tile.
        return ['empty' => [''], 'letter outside the base-32 alphabet' => ['u33da'], 'padded' => ['u33 ']];
    }

    // M086/S10-T04: the tile guard the neighbour helpers always had.
    #[Test]
    #[DataProvider('cellsThatAreNotAGeohash')]
    public function tile_bounds_refuse_a_cell_that_is_not_a_geohash(string $cell)
    {
        $this->expectException(\InvalidArgumentException::class);

        Geohash::applyBounds($this->aliasedLocations(), $cell, 'venues.latitude', 'venues.longitude');
    }

    // ── The nearby-games scaffold ────────────────────

    #[Test]
    public function nearby_open_returns_a_game_just_across_the_tile_edge(): void
    {
        // Berlin's tile, whose northern edge runs through the city.
        $edge = Geohash::prefixBounds('u33d')->maxLat;

        // 0.001° of latitude is about 110 m.
        $across = Location::factory()->create(['latitude' => $edge + 0.001, 'longitude' => 13.405]);
        $inside = Location::factory()->create(['latitude' => $edge - 0.001, 'longitude' => 13.405]);
        // The south-west corner of the parent cell u33: the same 3-character
        // prefix, but not adjacent to the tile or to any of its neighbours.
        $beyond = Location::factory()->create([
            'latitude' => Geohash::cellCentre('u330')['lat'],
            'longitude' => Geohash::cellCentre('u330')['lng'],
        ]);

        $this->assertSame('u33d', $this->tileOf($inside), 'Fixture: the venue is inside the tile');
        $this->assertContains($this->tileOf($across), Geohash::neighbors('u33d'), 'Fixture: the venue is in an adjacent tile');
        $this->assertSame('u33', substr($this->tileOf($beyond), 0, 3), 'Fixture: the venue shares the parent cell');
        $this->assertNotContains($this->tileOf($beyond), ['u33d', ...Geohash::neighbors('u33d')], 'Fixture: the venue is beyond the neighbourhood');

        $insideGame = $this->scheduledGameAt($inside);
        $acrossGame = $this->scheduledGameAt($across);
        $this->scheduledGameAt($beyond);

        $ids = Game::nearbyOpen('u33d')->get()->modelKeys();

        $this->assertEqualsCanonicalizing([$insideGame->id, $acrossGame->id], $ids, 'A game 110 m across the edge is nearby; one beyond the neighbourhood is not');
    }

    // ── Helpers ───────────────────────────────────────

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

    private function tileOf(Location $location): string
    {
        return Geohash::tilePrefix((float) $location->latitude, (float) $location->longitude, 4);
    }

    private function scheduledGameAt(Location $location): Game
    {
        return Game::factory()->withoutGameSystems()->create([
            'location_id' => $location->id,
            'status' => GameStatus::Scheduled->value,
            'date_time' => now()->addDays(3),
        ]);
    }
}
