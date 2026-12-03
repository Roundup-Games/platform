<?php

namespace Tests\Feature\Models;

use App\Enums\VenueType;
use App\Models\Campaign;
use App\Models\Game;
use App\Models\Location;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LocationModelTest extends TestCase
{
    use DatabaseTransactions;

    // ── Charter venue disclosure (D079, single-sourced shape) ──

    /** The one disclosable-set query: owner's campaigns ∪ owner's games ∪ the campaign's own location. */
    public function test_disclosable_to_scope_resolves_the_owner_disclosable_set(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();

        $ownCampaignVenue = Location::factory()->create(['name' => 'Own campaign venue']);
        Campaign::factory()->create([
            'owner_id' => $owner->id,
            'location_id' => $ownCampaignVenue->id,
        ]);

        $ownGameVenue = Location::factory()->create(['name' => 'Own game venue']);
        Game::factory()->create([
            'owner_id' => $owner->id,
            'location_id' => $ownGameVenue->id,
        ]);

        $campaignOwnVenue = Location::factory()->create(['name' => 'The campaign venue itself']);
        $campaign = Campaign::factory()->create([
            'owner_id' => $other->id, // even a venue inherited with the campaign stays disclosable
            'location_id' => $campaignOwnVenue->id,
        ]);

        Location::factory()->create(['name' => 'Foreign venue']); // nobody's, from this owner's view

        $disclosable = Location::query()
            ->disclosableTo((string) $owner->id, (string) $campaign->location_id)
            ->orderBy('name')
            ->get();

        $this->assertSame(
            [
                'Own campaign venue',
                'Own game venue',
                'The campaign venue itself',
            ],
            $disclosable->pluck('name')->all(),
        );
    }

    public function test_disclosable_to_scope_accepts_a_null_campaign_location(): void
    {
        $owner = User::factory()->create();
        $venue = Location::factory()->create();
        Campaign::factory()->create(['owner_id' => $owner->id, 'location_id' => $venue->id]);

        $this->assertTrue(
            Location::query()->disclosableTo((string) $owner->id, null)->whereKey($venue->id)->exists()
        );
    }

    // ── References (D351, D363; M086 / S07-T01) ───────────────

    /**
     * A member's home area is a hub, never a venue: users.location_id went
     * with the cut-over, and a location carries no users relation. A merge
     * and the orphan prune count games, campaigns and events only; the
     * relation would need that column back.
     */
    public function test_a_location_has_no_users_relation(): void
    {
        $this->assertFalse(method_exists(Location::class, 'users'));
    }

    // No find-or-create by place_id any more: VenueIntakeService is the one
    // creator of venue rows (M086/S05), keyed on the OpenStreetMap identity;
    // the legacy Google place id survives only as a secondary match basis.

    public function test_a_location_has_no_place_id_creator(): void
    {
        $this->assertFalse(method_exists(Location::class, 'findOrCreateByPlaceId'));
    }

    // ── Bounding Box Scope (query logic) ─────────────────────

    public function test_within_bounds_scope_returns_matching_locations(): void
    {
        $inside = Location::factory()->create([
            'latitude' => 52.52,
            'longitude' => 13.40,
            'place_id' => 'inside_1',
        ]);
        $outside = Location::factory()->create([
            'latitude' => 48.21,
            'longitude' => 16.37,
            'place_id' => 'outside_1',
        ]);

        $results = Location::withinBounds(52.43, 52.61, 13.26, 13.54)->get();

        $this->assertTrue($results->contains($inside));
        $this->assertFalse($results->contains($outside));
    }

    // ── Haversine Distance (mathematical correctness) ─────────

    public function test_distance_to_returns_approximate_km(): void
    {
        $location = Location::factory()->create([
            'latitude' => 52.5200,
            'longitude' => 13.4050,
        ]);

        // Berlin to Munich is approximately 505 km
        $distance = $location->distanceTo(48.1351, 11.5820);

        $this->assertGreaterThan(490, $distance);
        $this->assertLessThan(520, $distance);
    }

    // ── Full Address Formatting ───────────────────────────────

    public function test_full_address_formats_correctly(): void
    {
        $location = Location::factory()->create([
            'address' => 'Musterstraße 42',
            'postal_code' => '10115',
            'city' => 'Berlin',
            'country' => 'DEU',
        ]);

        $this->assertEquals('Musterstraße 42, 10115 Berlin', $location->fullAddress());
    }

    public function test_full_address_handles_missing_parts(): void
    {
        $location = Location::factory()->create([
            'address' => null,
            'postal_code' => null,
            'city' => 'Berlin',
            'country' => 'DEU',
        ]);

        $this->assertEquals('Berlin', $location->fullAddress());
    }

    // ── FK Nullification on Delete (data integrity) ───────────

    public function test_location_deleted_nullifies_game_fk(): void
    {
        $location = Location::factory()->create();
        $game = Game::factory()->create(['location_id' => $location->id]);

        $location->delete();

        $this->assertNull($game->fresh()->location_id);
    }

    // ── Venue lifecycle (D358): venueStatus() is derived, never stored ───

    public function test_venue_status_is_suggested_for_an_unverified_unmerged_row(): void
    {
        $location = Location::factory()->create([
            'is_verified' => false,
            'venue_type' => VenueType::Cafe,
        ]);

        $this->assertSame(Location::VENUE_STATUS_SUGGESTED, $location->venueStatus());
        $this->assertFalse($location->isMerged());
    }

    public function test_venue_status_is_verified_for_a_verified_row(): void
    {
        $location = Location::factory()->verifiedVenue()->create(['venue_type' => VenueType::Cafe]);

        $this->assertSame(Location::VENUE_STATUS_VERIFIED, $location->venueStatus());
    }

    public function test_venue_status_is_merged_for_a_tombstone_even_when_it_is_verified(): void
    {
        $survivor = Location::factory()->verifiedVenue()->create(['venue_type' => VenueType::Cafe]);
        $tombstone = Location::factory()->verifiedVenue()->mergedInto($survivor)->create([
            'venue_type' => VenueType::Cafe,
            'slug' => 'verified-tombstone',
        ]);

        // A tombstone keeps the is_verified it had; merged still wins.
        $this->assertTrue($tombstone->is_verified);
        $this->assertTrue($tombstone->isMerged());
        $this->assertSame(Location::VENUE_STATUS_MERGED, $tombstone->venueStatus());
    }

    // ── The `unmerged` global scope ──────────────────────────────────────

    public function test_the_unmerged_scope_hides_a_tombstone_from_every_default_read(): void
    {
        $live = Location::factory()->create();
        $tombstone = Location::factory()->mergedInto($live)->create(['slug' => 'hidden-tombstone']);

        // By key, by slug, and in a listing — a tombstone is never returned.
        $this->assertNull(Location::find($tombstone->id));
        $this->assertNull(Location::where('slug', 'hidden-tombstone')->first());
        $this->assertSame(
            [$live->id],
            Location::query()->whereKey([$live->id, $tombstone->id])->pluck('id')->all(),
        );

        // Opting out is the only way to read one.
        $this->assertTrue(
            Location::withoutGlobalScope('unmerged')->whereKey($tombstone->id)->exists(),
        );
    }

    public function test_merged_into_resolves_the_survivor_and_merge_survivor_follows_a_chain(): void
    {
        $end = Location::factory()->create();
        $middle = Location::factory()->mergedInto($end)->create();
        $first = Location::factory()->mergedInto($middle)->create();

        // The relation reads past the scope: the middle hop is a tombstone too.
        $this->assertTrue($first->mergedInto->is($middle));
        $this->assertNull($end->mergedInto);

        $this->assertTrue($first->mergeSurvivor()->is($end));
        $this->assertTrue($middle->mergeSurvivor()->is($end));
        $this->assertNull($end->mergeSurvivor());
    }

    public function test_merge_survivor_resolves_a_cycle_to_nothing(): void
    {
        $a = Location::factory()->create();
        $b = Location::factory()->create();

        Location::withoutGlobalScope('unmerged')->whereKey($a->id)->update(['merged_into_id' => $b->id]);
        Location::withoutGlobalScope('unmerged')->whereKey($b->id)->update(['merged_into_id' => $a->id]);

        // A broken chain resolves to nothing instead of looping.
        $this->assertNull($a->fresh()->mergeSurvivor());
        $this->assertNull($b->fresh()->mergeSurvivor());
    }

    public function test_deleting_a_survivor_takes_its_tombstones_with_it(): void
    {
        $survivor = Location::factory()->create();
        $tombstone = Location::factory()->mergedInto($survivor)->create();
        $older = Location::factory()->mergedInto($tombstone)->create();

        $survivor->delete();

        // Without this a bare delete would hand every tombstone back its
        // visibility (merged_into_id is ON DELETE SET NULL).
        $this->assertNull(Location::withoutGlobalScope('unmerged')->find($tombstone->id));
        $this->assertNull(Location::withoutGlobalScope('unmerged')->find($older->id));
    }

    // ── OSM identity (D357) ──────────────────────────────────────────────

    public function test_the_osm_triple_is_unique_among_live_rows_and_free_for_a_tombstone(): void
    {
        $live = Location::factory()->create([
            'osm_type' => 'N',
            'osm_id' => 1234567,
            'osm_class' => 'cafe',
            'wikidata_id' => 'Q123',
        ]);

        $this->assertSame(1234567, $live->fresh()->osm_id);
        $this->assertSame('N', $live->fresh()->osm_type);

        // A second live row with the same identity is refused by the database.
        // The savepoint keeps the test transaction usable after the violation.
        try {
            DB::transaction(fn () => Location::factory()->create([
                'osm_type' => 'N',
                'osm_id' => 1234567,
                'osm_class' => 'cafe',
            ]), 1);
            $this->fail('A second live venue with the same OSM identity must be refused.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('locations_osm_identity_unique', $e->getMessage());
        }

        // A tombstone keeps its identity next to the survivor's.
        $tombstone = Location::factory()->mergedInto($live)->create([
            'osm_type' => 'N',
            'osm_id' => 1234567,
            'osm_class' => 'cafe',
        ]);
        $this->assertTrue($tombstone->isMerged());

        // Legacy rows without an identity never collide with each other.
        Location::factory()->create();
        Location::factory()->create();

        $this->assertTrue(Location::query()->whereKey($live->id)->exists());
    }

    public function test_merged_into_id_is_indexed_and_set_null_on_delete(): void
    {
        $indexNames = collect(Schema::getIndexes('locations'))->pluck('name');

        $this->assertTrue($indexNames->contains('locations_merged_into_id_index'));
        $this->assertTrue($indexNames->contains('locations_osm_identity_unique'));

        $foreignKey = collect(Schema::getForeignKeys('locations'))
            ->firstWhere('name', 'locations_merged_into_id_foreign');

        $this->assertNotNull($foreignKey);
        $this->assertSame('set null', $foreignKey['on_delete']);
    }
}
