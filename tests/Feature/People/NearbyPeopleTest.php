<?php

namespace Tests\Feature\People;

use App\Livewire\People\PeoplePage;
use App\Models\City;
use App\Models\User;
use App\Services\Geohash;
use App\Services\PeopleDiscoveryService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\CreatesUsers;

class NearbyPeopleTest extends TestCase
{
    use CreatesUsers;
    use DatabaseTransactions;

    // Berlin coordinates (Mitte area)
    private const LAT = 52.5163;

    private const LNG = 13.3777;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create([
            'profile_complete' => true,
            'email_verified_at' => now(),
        ]);
        Cache::flush();
    }

    // ── Helpers ──────────────────────────────────────

    private function createUserWithLinkedLocation(float $lat, float $lng, array $overrides = []): User
    {
        return $this->createUserWithLocation($lat, $lng, $overrides);
    }

    /**
     * Replace the test's viewer with one whose home area (D351) is a hub
     * whose centroid is where the old fixture put the viewer's linked
     * location. Nothing in these tests refers to the unpositioned viewer
     * setUp creates.
     */
    private function createViewerAt(float $lat, float $lng): User
    {
        $hub = City::factory()->canonical(['latitude' => $lat, 'longitude' => $lng])->create();

        return User::factory()->withHomeArea($hub)->create([
            'profile_complete' => true,
            'email_verified_at' => now(),
        ]);
    }

    // ── Nearby tab rendering ────────────────────────

    // smoke: nearby tab shows no-location state then falls back to guest location
    #[Group('smoke')]
    public function test_nearby_tab_shows_no_location_state_then_falls_back_to_guest_location(): void
    {
        // User with no home area and no guest location → noLocation = true
        $component = Livewire::actingAs($this->user)
            ->test(PeoplePage::class)
            ->set('activeTab', 'nearby')
            ->assertSet('nearbyUsers.noLocation', true);

        // Now set guest location — should fall back to it
        $nearby = $this->createUserWithLinkedLocation(48.1351 + 0.001, 11.5820, ['name' => 'Guest Nearby']);

        // Pre-warm discovery cache (async warming is normally done via background job).
        // Must happen before the component reads nearbyUsers so the cache is hot.
        app(PeopleDiscoveryService::class)
            ->computeAndCache($this->user, 48.1351, 11.5820);

        // Fresh component so computed cache is clean and picks up the warmed cache
        $component = Livewire::actingAs($this->user)
            ->test(PeoplePage::class)
            ->call('onGuestLocationUpdated', 48.1351, 11.5820, 'test')
            ->set('activeTab', 'nearby');

        $nearbyUsers = $component->get('nearbyUsers');
        $this->assertFalse($nearbyUsers['noLocation']);
        $this->assertEquals('ok', $nearbyUsers['status']);
        $ids = collect($nearbyUsers['results']->items())->pluck('user_id');
        $this->assertTrue($ids->contains($nearby->id));
    }

    // smoke: nearby shows results with linked location
    #[Group('smoke')]
    public function test_nearby_tab_shows_results_when_user_has_linked_location(): void
    {
        $this->user = $this->createViewerAt(self::LAT, self::LNG);

        // Create a nearby candidate
        $nearby = $this->createUserWithLinkedLocation(self::LAT + 0.001, self::LNG, ['name' => 'Nearby Player']);

        Livewire::actingAs($this->user)
            ->test(PeoplePage::class)
            ->set('activeTab', 'nearby');

        // Access the computed property and verify
        $component = Livewire::actingAs($this->user)
            ->test(PeoplePage::class);
        $component->set('activeTab', 'nearby');

        $nearbyUsers = $component->get('nearbyUsers');
        $this->assertFalse($nearbyUsers['noLocation']);
        $this->assertEquals('ok', $nearbyUsers['status']);
        $this->assertEquals(1, $nearbyUsers['results']->total());
    }

    public function test_nearby_tab_uses_linked_location_over_guest_location(): void
    {
        $this->user = $this->createViewerAt(self::LAT, self::LNG);

        // Create candidate near the linked location
        $nearbyLinked = $this->createUserWithLinkedLocation(self::LAT + 0.001, self::LNG, ['name' => 'Near Linked']);

        // Create candidate near a different (guest) location — Munich
        $nearbyGuest = $this->createUserWithLinkedLocation(48.1351 + 0.001, 11.5820, ['name' => 'Near Guest']);

        $component = Livewire::actingAs($this->user)
            ->test(PeoplePage::class);

        // Set guest location to Munich
        $component->call('onGuestLocationUpdated', 48.1351, 11.5820, 'test');
        $component->set('activeTab', 'nearby');

        $nearbyUsers = $component->get('nearbyUsers');
        $ids = collect($nearbyUsers['results']->items())->pluck('user_id');

        // Should find the user near linked location (Berlin), not near guest location (Munich)
        $this->assertTrue($ids->contains($nearbyLinked->id), 'Should find candidate near linked location');
        $this->assertFalse($ids->contains($nearbyGuest->id), 'Should not find candidate near guest location');
    }

    // Stage 2 delta pin: 0.0/0.0 (equator + prime meridian) is a VALID
    // coordinate, not "missing" — the old truthy checks ($location->latitude)
    // dropped a legit Null-Island-adjacent location to the no-location state.
    public function test_linked_location_at_exactly_zero_coordinates_counts_as_valid(): void
    {
        $this->user = $this->createViewerAt(0.0, 0.0);

        // A candidate ~111 m north of the equator at the prime meridian
        $nearby = $this->createUserWithLinkedLocation(0.001, 0.0, ['name' => 'Null Island Neighbor']);

        $component = Livewire::actingAs($this->user)
            ->test(PeoplePage::class);
        $component->set('activeTab', 'nearby');

        $nearbyUsers = $component->get('nearbyUsers');
        $this->assertFalse($nearbyUsers['noLocation'], '0.0/0.0 must resolve as a located viewer');
        $this->assertEquals('ok', $nearbyUsers['status']);
        $ids = collect($nearbyUsers['results']->items())->pluck('user_id');
        $this->assertTrue($ids->contains($nearby->id), 'Nearby search must run from the 0.0/0.0 origin');
    }

    // ── followFromNearby action ──────────────────────

    public function test_follow_from_nearby_creates_follow_relationship(): void
    {
        $this->user = $this->createViewerAt(self::LAT, self::LNG);

        $nearby = $this->createUserWithLinkedLocation(self::LAT + 0.001, self::LNG, ['name' => 'Follow Target']);

        $this->assertFalse($this->user->isFollowing($nearby));

        Livewire::actingAs($this->user)
            ->test(PeoplePage::class)
            ->set('activeTab', 'nearby')
            ->call('followFromNearby', $nearby->id)
            ->assertSee(__('common.flash_now_following', ['name' => 'Follow Target']));

        $this->assertTrue($this->user->fresh()->isFollowing($nearby));
    }

    public function test_follow_from_nearby_removes_user_from_results(): void
    {
        $this->user = $this->createViewerAt(self::LAT, self::LNG);

        $nearby = $this->createUserWithLinkedLocation(self::LAT + 0.001, self::LNG, ['name' => 'Will Disappear']);

        $component = Livewire::actingAs($this->user)
            ->test(PeoplePage::class);
        $component->set('activeTab', 'nearby');

        // Verify candidate appears initially
        $beforeFollow = $component->get('nearbyUsers');
        $this->assertEquals(1, $beforeFollow['results']->total());

        // Follow the candidate
        $component->call('followFromNearby', $nearby->id);

        // After follow, the nearby results should be refreshed (followed users excluded)
        $afterFollow = $component->get('nearbyUsers');
        $this->assertEquals(0, $afterFollow['results']->total());
    }

    // ── nearbyCount ──────────────────────────────────

    public function test_nearby_count_reflects_total_candidates(): void
    {
        $this->user = $this->createViewerAt(self::LAT, self::LNG);

        // Create 3 nearby candidates
        for ($i = 1; $i <= 3; $i++) {
            $this->createUserWithLinkedLocation(self::LAT + (0.001 * $i), self::LNG);
        }

        $component = Livewire::actingAs($this->user)
            ->test(PeoplePage::class);
        $component->set('activeTab', 'nearby');

        $component->assertSet('nearbyCount', 3);
    }

    // ── Tiers ──────────────────────────────────────────

    // D361: the eight tiles around the viewer's rank second; the rest of the
    // parent cell, the older widening, ranks third.
    public function test_a_member_in_an_adjacent_tile_ranks_in_tier_2_ahead_of_tier_3(): void
    {
        $this->user = $this->createViewerAt(self::LAT, self::LNG);
        $tile = Geohash::tilePrefix(self::LAT, self::LNG, 4);

        $this->assertSame('u33d', $tile, 'Fixture: the viewer lives in the tile that holds Berlin\'s centre');
        $this->assertContains('u337', Geohash::neighbors($tile), 'Fixture: u337 is the tile north of it');

        $sameTile = $this->createUserWithLinkedLocation(self::LAT + 0.001, self::LNG, ['name' => 'Same Tile']);
        $adjacentTile = $this->createMemberInTile('u337', 'Adjacent Tile');
        $parentCell = $this->createMemberInTile('u330', 'Parent Cell');

        $this->assertNotContains('u330', ['u33d', ...Geohash::neighbors($tile)], 'Fixture: u330 shares the parent cell u33 but is not adjacent');

        // The job hands the service the member's stored home coordinates.
        app(PeopleDiscoveryService::class)->computeAndCache($this->user, self::LAT, self::LNG);

        $nearbyUsers = Livewire::actingAs($this->user)
            ->test(PeoplePage::class)
            ->set('activeTab', 'nearby')
            ->get('nearbyUsers');

        $this->assertEquals('ok', $nearbyUsers['status']);

        $ranked = collect($nearbyUsers['results']->items());
        $this->assertCount(3, $ranked, 'Every tier is found');

        $tiers = $ranked->pluck('tier', 'user_id');
        $this->assertSame(1, $tiers[$sameTile->id] ?? null, 'The viewer\'s own tile is tier 1');
        $this->assertSame(2, $tiers[$adjacentTile->id] ?? null, 'An adjacent tile is tier 2');
        $this->assertSame(3, $tiers[$parentCell->id] ?? null, 'The rest of the parent cell is tier 3');

        $order = $ranked->pluck('user_id')->all();
        $this->assertLessThan(
            array_search($parentCell->id, $order, true),
            array_search($adjacentTile->id, $order, true),
            'At equal compatibility the adjacent tile ranks ahead of the parent cell',
        );
    }

    /**
     * A member whose hub sits at the centre of the given geohash-4 tile: they
     * are stored at that centre, so the tile is their home tile.
     */
    private function createMemberInTile(string $tile, string $name): User
    {
        $centre = Geohash::cellCentre($tile);
        $hub = City::factory()->canonical([
            'latitude' => sprintf('%.7F', $centre['lat']),
            'longitude' => sprintf('%.7F', $centre['lng']),
        ])->create();

        $member = User::factory()->withHomeArea($hub)->create([
            'profile_complete' => true,
            'email_verified_at' => now(),
            'name' => $name,
        ]);

        $this->assertSame($tile, $member->home_geohash_4, 'Fixture: the member lives in the requested tile');

        return $member;
    }
}
