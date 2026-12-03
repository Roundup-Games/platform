<?php

namespace Tests\Feature\Services;

use App\Enums\VenueType;
use App\Models\Campaign;
use App\Models\Event;
use App\Models\Game;
use App\Models\Location;
use App\Models\User;
use App\Services\VenueSearchService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

#[Group('venue')]
class VenueSearchServiceTest extends TestCase
{
    use DatabaseTransactions;

    private VenueSearchService $service;

    // Berlin Alexanderplatz
    private float $centerLat = 52.5219;

    private float $centerLng = 13.4117;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new VenueSearchService;
    }

    #[Test]
    public function search_returns_only_verified_venues(): void
    {
        Location::factory()->create([
            'name' => 'Unverified Place',
            'city' => 'Berlin',
            'is_verified' => false,
            'latitude' => 52.52,
            'longitude' => 13.41,
        ]);

        $verified = Location::factory()->create([
            'name' => 'Verified Cafe',
            'city' => 'Berlin',
            'is_verified' => true,
            'venue_type' => VenueType::Cafe,
            'latitude' => 52.52,
            'longitude' => 13.41,
        ]);

        $results = $this->service->search(lat: $this->centerLat, lng: $this->centerLng);

        $this->assertCount(1, $results);
        $this->assertEquals($verified->id, $results->first()->id);
    }

    #[Test]
    public function search_orders_by_proximity(): void
    {
        $far = Location::factory()->create([
            'name' => 'Far Venue',
            'city' => 'Berlin',
            'is_verified' => true,
            'latitude' => 52.55,
            'longitude' => 13.45,
        ]);

        $near = Location::factory()->create([
            'name' => 'Near Venue',
            'city' => 'Berlin',
            'is_verified' => true,
            'latitude' => 52.523,
            'longitude' => 13.413,
        ]);

        $results = $this->service->search(lat: $this->centerLat, lng: $this->centerLng);

        $this->assertCount(2, $results);
        $this->assertEquals($near->id, $results->first()->id);
        $this->assertEquals($far->id, $results->last()->id);
        $this->assertLessThan($results->last()->distanceKm, $results->first()->distanceKm);
    }

    #[Test]
    public function search_filters_by_text_query(): void
    {
        Location::factory()->create([
            'name' => 'Board Game Cafe',
            'city' => 'Berlin',
            'is_verified' => true,
            'latitude' => 52.52,
            'longitude' => 13.41,
        ]);

        Location::factory()->create([
            'name' => 'Dice Emporium',
            'city' => 'Berlin',
            'is_verified' => true,
            'latitude' => 52.52,
            'longitude' => 13.41,
        ]);

        $results = $this->service->search(
            lat: $this->centerLat,
            lng: $this->centerLng,
            query: 'Board',
        );

        $this->assertCount(1, $results);
        $this->assertEquals('Board Game Cafe', $results->first()->name);
    }

    #[Test]
    public function search_filters_by_city_in_query(): void
    {
        Location::factory()->create([
            'name' => 'Game Store',
            'city' => 'Berlin',
            'is_verified' => true,
            'latitude' => 52.52,
            'longitude' => 13.41,
        ]);

        Location::factory()->create([
            'name' => 'Game Store',
            'city' => 'Munich',
            'is_verified' => true,
            'latitude' => 48.14,
            'longitude' => 11.58,
        ]);

        $results = $this->service->search(
            lat: $this->centerLat,
            lng: $this->centerLng,
            query: 'Munich',
            radiusKm: 600,
        );

        $this->assertCount(1, $results);
        $this->assertEquals('Munich', $results->first()->city);
    }

    #[Test]
    public function search_without_coordinates_falls_back_to_alphabetical(): void
    {
        Location::factory()->create([
            'name' => 'Zebra Venue',
            'city' => 'Berlin',
            'is_verified' => true,
            'latitude' => 52.52,
            'longitude' => 13.41,
        ]);

        Location::factory()->create([
            'name' => 'Alpha Venue',
            'city' => 'Berlin',
            'is_verified' => true,
            'latitude' => 52.52,
            'longitude' => 13.41,
        ]);

        $results = $this->service->search(lat: null, lng: null);

        $this->assertCount(2, $results);
        $this->assertEquals('Alpha Venue', $results->first()->name);
        $this->assertNull($results->first()->distanceKm);
    }

    #[Test]
    public function search_filters_by_venue_type(): void
    {
        Location::factory()->create([
            'name' => 'Board Cafe',
            'city' => 'Berlin',
            'is_verified' => true,
            'venue_type' => VenueType::Cafe,
            'latitude' => 52.52,
            'longitude' => 13.41,
        ]);

        Location::factory()->create([
            'name' => 'Game Store',
            'city' => 'Berlin',
            'is_verified' => true,
            'venue_type' => VenueType::Flgs,
            'latitude' => 52.52,
            'longitude' => 13.41,
        ]);

        $results = $this->service->search(
            lat: $this->centerLat,
            lng: $this->centerLng,
            venueType: 'flgs',
        );

        $this->assertCount(1, $results);
        $this->assertEquals('Game Store', $results->first()->name);
    }

    #[Test]
    public function search_respects_radius_limit(): void
    {
        // Create a venue 100km+ away (Hamburg area)
        Location::factory()->create([
            'name' => 'Hamburg Venue',
            'city' => 'Hamburg',
            'is_verified' => true,
            'latitude' => 53.55,
            'longitude' => 9.99,
        ]);

        Location::factory()->create([
            'name' => 'Berlin Venue',
            'city' => 'Berlin',
            'is_verified' => true,
            'latitude' => 52.523,
            'longitude' => 13.413,
        ]);

        $results = $this->service->search(
            lat: $this->centerLat,
            lng: $this->centerLng,
            radiusKm: 10,
        );

        $this->assertCount(1, $results);
        $this->assertEquals('Berlin Venue', $results->first()->name);
    }

    #[Test]
    public function search_respects_limit(): void
    {
        for ($i = 0; $i < 5; $i++) {
            Location::factory()->create([
                'name' => "Venue {$i}",
                'city' => 'Berlin',
                'is_verified' => true,
                'latitude' => 52.52 + ($i * 0.001),
                'longitude' => 13.41 + ($i * 0.001),
            ]);
        }

        $results = $this->service->search(
            lat: $this->centerLat,
            lng: $this->centerLng,
            limit: 3,
        );

        $this->assertCount(3, $results);
    }

    #[Test]
    public function search_treats_like_wildcards_in_the_query_as_text(): void
    {
        Location::factory()->verifiedVenue()->create([
            'name' => 'Under_Score Cafe',
            'city' => 'Berlin',
            'latitude' => 52.52,
            'longitude' => 13.41,
        ]);
        Location::factory()->verifiedVenue()->create([
            'name' => 'Plain Cafe',
            'city' => 'Berlin',
            'latitude' => 52.52,
            'longitude' => 13.41,
        ]);

        // Unescaped, "_" would match any single character and list both.
        $results = $this->service->search(lat: null, lng: null, query: '_');

        $this->assertEquals(['Under_Score Cafe'], $results->pluck('name')->all());
    }

    #[Test]
    public function find_venue_returns_verified_location(): void
    {
        $venue = Location::factory()->create([
            'is_verified' => true,
            'venue_type' => VenueType::Cafe,
        ]);

        $found = $this->service->findVenue($venue->id);

        $this->assertNotNull($found);
        $this->assertEquals($venue->id, $found->id);
    }

    #[Test]
    public function find_venue_returns_null_for_unverified(): void
    {
        $location = Location::factory()->create(['is_verified' => false]);

        $found = $this->service->findVenue($location->id);

        $this->assertNull($found);
    }

    #[Test]
    public function find_venue_returns_null_for_nonexistent(): void
    {
        $found = $this->service->findVenue('00000000-0000-0000-0000-000000000000');

        $this->assertNull($found);
    }

    // ── Suggested places a host may reuse (D358) ──────

    #[Test]
    public function search_returns_a_suggested_place_two_owners_use(): void
    {
        $shared = $this->suggestedPlace('Shared Hideout');
        Game::factory()->create(['owner_id' => User::factory()->create(), 'location_id' => $shared->id]);
        Campaign::factory()->create(['owner_id' => User::factory()->create(), 'location_id' => $shared->id]);

        // A host who never used it: the two owners make it reusable for everyone.
        $results = $this->service->search(lat: null, lng: null, query: 'Shared Hideout', host: User::factory()->create());

        $this->assertEquals([$shared->id], $results->pluck('id')->all());
    }

    #[Test]
    public function search_hides_a_suggested_place_only_one_owner_uses(): void
    {
        // Two sessions, one owner: the count is over distinct owners, not rows.
        $private = $this->suggestedPlace('Private Hideout');
        Game::factory()->count(2)->create(['owner_id' => User::factory()->create(), 'location_id' => $private->id]);

        $results = $this->service->search(lat: null, lng: null, query: 'Private Hideout', host: User::factory()->create());

        $this->assertCount(0, $results);
    }

    #[Test]
    public function search_returns_the_hosts_own_suggested_places(): void
    {
        $host = User::factory()->create();
        $viaGame = $this->suggestedPlace('Hideout Via Game');
        $viaCampaign = $this->suggestedPlace('Hideout Via Campaign');
        $viaEvent = $this->suggestedPlace('Hideout Via Event');
        Game::factory()->create(['owner_id' => $host, 'location_id' => $viaGame->id]);
        Campaign::factory()->create(['owner_id' => $host, 'location_id' => $viaCampaign->id]);
        Event::factory()->create(['organizer_id' => $host, 'location_id' => $viaEvent->id]);

        $own = $this->service->search(lat: null, lng: null, query: 'Hideout', host: $host);

        $this->assertEqualsCanonicalizing([$viaGame->id, $viaCampaign->id, $viaEvent->id], $own->pluck('id')->all());
    }

    #[Test]
    public function search_returns_a_suggested_place_two_organizers_use_through_events_only(): void
    {
        // An organizer event places it the same way a host's game does (R122):
        // two distinct organizers make the place reusable for everyone, with
        // no game or campaign ever having referenced it.
        $shared = $this->suggestedPlace('Organizer Hideout');
        Event::factory()->create(['organizer_id' => User::factory()->create(), 'location_id' => $shared->id]);
        Event::factory()->create(['organizer_id' => User::factory()->create(), 'location_id' => $shared->id]);

        $results = $this->service->search(lat: null, lng: null, query: 'Organizer Hideout', host: User::factory()->create());

        $this->assertEquals([$shared->id], $results->pluck('id')->all());
    }

    #[Test]
    public function search_hides_a_suggested_place_only_one_organizer_uses_through_events(): void
    {
        $private = $this->suggestedPlace('Organizer Private Hideout');
        Event::factory()->count(2)->create(['organizer_id' => User::factory()->create(), 'location_id' => $private->id]);

        $results = $this->service->search(lat: null, lng: null, query: 'Organizer Private', host: User::factory()->create());

        $this->assertCount(0, $results);
    }

    #[Test]
    public function search_never_returns_a_merged_tombstone(): void
    {
        $survivor = Location::factory()->verifiedVenue()->create([
            'name' => 'Merged Cafe',
            'city' => 'Berlin',
            'latitude' => 52.52,
            'longitude' => 13.41,
        ]);
        // A tombstone keeps the verification it had, so it must not leak as a verified row.
        Location::factory()->verifiedVenue()->mergedInto($survivor)->create([
            'name' => 'Merged Cafe Duplicate',
            'city' => 'Berlin',
            'latitude' => 52.52,
            'longitude' => 13.41,
        ]);
        Location::factory()->mergedInto($survivor)->create([
            'name' => 'Merged Cafe Suggested Duplicate',
            'city' => 'Berlin',
            'latitude' => 52.52,
            'longitude' => 13.41,
        ]);

        $alphabetical = $this->service->search(lat: null, lng: null, query: 'Merged Cafe');
        $proximity = $this->service->search(lat: $this->centerLat, lng: $this->centerLng, query: 'Merged Cafe');

        $this->assertEquals([$survivor->id], $alphabetical->pluck('id')->all());
        $this->assertEquals([$survivor->id], $proximity->pluck('id')->all());
    }

    #[Test]
    public function search_returns_the_hosts_place_without_coordinates_after_the_nearby_ones(): void
    {
        $host = User::factory()->create();
        // The typed-text fallback: a place the geocoder never found.
        $typed = Location::factory()->create([
            'name' => 'Typed Place',
            'city' => 'Berlin',
            'is_verified' => false,
            'latitude' => null,
            'longitude' => null,
        ]);
        Game::factory()->create(['owner_id' => $host, 'location_id' => $typed->id]);
        $near = Location::factory()->verifiedVenue()->create([
            'name' => 'Near Venue',
            'city' => 'Berlin',
            'latitude' => 52.523,
            'longitude' => 13.413,
        ]);

        $alphabetical = $this->service->search(lat: null, lng: null, query: 'Typed Place', host: $host);
        $proximity = $this->service->search(lat: $this->centerLat, lng: $this->centerLng, host: $host);
        $full = $this->service->search(lat: $this->centerLat, lng: $this->centerLng, host: $host, limit: 1);

        $this->assertEquals([$typed->id], $alphabetical->pluck('id')->all());
        $this->assertEquals([$near->id, $typed->id], $proximity->pluck('id')->all());
        $this->assertNull($proximity->last()->distanceKm);
        // No room left: the place with a distance is never displaced.
        $this->assertEquals([$near->id], $full->pluck('id')->all());
    }

    #[Test]
    public function find_venue_returns_a_suggested_place_the_host_may_reuse(): void
    {
        $host = User::factory()->create();
        $own = $this->suggestedPlace('Own Hideout');
        Game::factory()->create(['owner_id' => $host, 'location_id' => $own->id]);
        $shared = $this->suggestedPlace('Shared Hideout');
        Game::factory()->create(['owner_id' => User::factory()->create(), 'location_id' => $shared->id]);
        Campaign::factory()->create(['owner_id' => User::factory()->create(), 'location_id' => $shared->id]);
        $foreign = $this->suggestedPlace('Foreign Hideout');
        Game::factory()->create(['owner_id' => User::factory()->create(), 'location_id' => $foreign->id]);

        $this->assertEquals($own->id, $this->service->findVenue($own->id, $host)?->id);
        $this->assertEquals($shared->id, $this->service->findVenue($shared->id, $host)?->id);
        $this->assertNull($this->service->findVenue($foreign->id, $host));
    }

    #[Test]
    public function find_venue_returns_null_for_a_merged_tombstone(): void
    {
        $survivor = Location::factory()->verifiedVenue()->create();
        $tombstone = Location::factory()->verifiedVenue()->mergedInto($survivor)->create();

        $this->assertNull($this->service->findVenue($tombstone->id));
    }

    /** A suggested place (unverified, D358) from the intake, in Berlin. */
    private function suggestedPlace(string $name): Location
    {
        return Location::factory()->create([
            'name' => $name,
            'city' => 'Berlin',
            'is_verified' => false,
            'source' => 'venue',
            'latitude' => 52.52,
            'longitude' => 13.41,
        ]);
    }
}
