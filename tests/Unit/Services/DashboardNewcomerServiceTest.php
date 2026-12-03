<?php

namespace Tests\Unit\Services;

use App\Enums\GameStatus;
use App\Enums\ParticipantStatus;
use App\Models\City;
use App\Models\Game;
use App\Models\GameParticipant;
use App\Models\GameSystem;
use App\Models\Location;
use App\Models\User;
use App\Services\DashboardCacheService;
use App\Services\DashboardEstablishedService;
use App\Services\DashboardNewcomerService;
use App\Services\Geohash;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

class DashboardNewcomerServiceTest extends TestCase
{
    use DatabaseTransactions;

    private DashboardNewcomerService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new DashboardNewcomerService(
            new DashboardCacheService(
                new DashboardEstablishedService,
                new DashboardNewcomerService,
            ),
        );
        Cache::flush();
    }

    // ── computeWelcomeData ──────────────────────────────────────────────

    public function test_compute_welcome_data_returns_first_name(): void
    {
        $user = $this->makeUser(name: 'Jane Doe');

        $result = $this->service->computeWelcomeData($user);

        $this->assertSame('Jane', $result['first_name']);
    }

    public function test_compute_welcome_data_falls_back_to_adventurer_for_empty_name(): void
    {
        $user = $this->makeUser(name: '');

        $result = $this->service->computeWelcomeData($user);

        $this->assertSame('Adventurer', $result['first_name']);
    }

    public function test_compute_welcome_data_returns_city_from_home_area(): void
    {
        // The member's home area is their position (D351): the hub names the
        // city and its centroid places them.
        $berlin = $this->makeHubAt(52.52, 13.405, 'Berlin');
        $user = $this->makeMemberOn($berlin);

        $result = $this->service->computeWelcomeData($user);

        $this->assertSame('Berlin', $result['city']);
        $this->assertTrue($result['has_location']);
    }

    public function test_compute_welcome_data_names_a_hub_without_a_centroid_but_reports_no_position(): void
    {
        // A legacy registry row carries no centroid until the rebuild adopts
        // it: a member put on it belongs to the city but is placed nowhere.
        $legacy = City::factory()->create(['city' => 'Legacy Hub']);
        $user = $this->makeMemberOn($legacy);

        $result = $this->service->computeWelcomeData($user);

        $this->assertSame('Legacy Hub', $result['city']);
        $this->assertFalse($result['has_location']);
        $this->assertSame(0, $result['matching_games_count']);
    }

    public function test_compute_welcome_data_ignores_the_residual_columns_of_a_deleted_hub(): void
    {
        // An admin deleting a hub nulls home_city_id (ON DELETE SET NULL) and
        // leaves the other home columns behind: that member has no position.
        $hub = $this->makeHubAt(52.52, 13.405, 'Gone Hub');
        $user = $this->makeMemberOn($hub);
        $hub->delete();
        $user->refresh();

        $this->assertNotNull($user->home_geohash_4, 'Fixture: the residual tile is still on the row');

        $result = $this->service->computeWelcomeData($user);

        $this->assertNull($result['city']);
        $this->assertFalse($result['has_location']);
        $this->assertSame(0, $result['matching_games_count']);
    }

    public function test_compute_welcome_data_detects_no_location(): void
    {
        $user = $this->makeUser();

        $result = $this->service->computeWelcomeData($user);

        $this->assertNull($result['city']);
        $this->assertFalse($result['has_location']);
    }

    public function test_compute_welcome_data_returns_preferred_systems(): void
    {
        $user = $this->makeUser();
        $system = GameSystem::create(['name' => 'D&D 5e', 'slug' => 'dnd-5e']);
        $user->gameSystemPreferences()->attach($system->id, ['preference_type' => 'favorite']);

        $result = $this->service->computeWelcomeData($user);

        $this->assertCount(1, $result['preferred_systems']);
        $this->assertSame('D&D 5e', $result['preferred_systems'][0]);

        // Cleanup
        $user->gameSystemPreferences()->detach();
    }

    public function test_compute_welcome_data_limits_preferred_systems_to_three(): void
    {
        $user = $this->makeUser();
        $systems = [];
        for ($i = 1; $i <= 5; $i++) {
            $systems[] = GameSystem::create(['name' => "System $i", 'slug' => "system-$i"]);
        }
        foreach ($systems as $system) {
            $user->gameSystemPreferences()->attach($system->id, ['preference_type' => 'favorite']);
        }

        $result = $this->service->computeWelcomeData($user);

        $this->assertCount(3, $result['preferred_systems']);

        // Cleanup
        $user->gameSystemPreferences()->detach();
    }

    public function test_compute_welcome_data_returns_matching_games_count_zero_without_location(): void
    {
        $user = $this->makeUser();

        $result = $this->service->computeWelcomeData($user);

        $this->assertSame(0, $result['matching_games_count']);
    }

    public function test_welcome_message_key_with_matches(): void
    {
        $user = $this->makeMemberOn($this->makeHubAt(52.52, 13.405, 'Berlin'));

        // No preferred systems => no matches
        $result = $this->service->computeWelcomeData($user);

        // Without preferred systems, key should be welcome_with_location
        $this->assertSame('welcome_with_location', $result['welcome_message_key']);
    }

    public function test_welcome_message_key_basic(): void
    {
        $user = $this->makeUser();

        $result = $this->service->computeWelcomeData($user);

        $this->assertSame('welcome_basic', $result['welcome_message_key']);
    }

    public function test_welcome_message_key_with_preferences(): void
    {
        $user = $this->makeUser();
        $system = GameSystem::create(['name' => 'Pathfinder', 'slug' => 'pathfinder']);
        $user->gameSystemPreferences()->attach($system->id, ['preference_type' => 'favorite']);

        $result = $this->service->computeWelcomeData($user);

        // Has preferences but no location
        $this->assertSame('welcome_with_preferences', $result['welcome_message_key']);

        $user->gameSystemPreferences()->detach();
    }

    // ── computeProgressTracker ──────────────────────────────────────────

    public function test_progress_tracker_starts_at_step_1(): void
    {
        $user = $this->makeUser(profileComplete: false);

        $result = $this->service->computeProgressTracker($user);

        $this->assertSame(1, $result['current_step']);
        $this->assertSame(0, $result['completion_percentage']);
        $this->assertCount(4, $result['steps']);
        $this->assertFalse($result['steps'][0]['is_complete']);
    }

    public function test_progress_tracker_step_1_complete_when_profile_complete(): void
    {
        $user = $this->makeUser(profileComplete: true);

        $result = $this->service->computeProgressTracker($user);

        $this->assertTrue($result['steps'][0]['is_complete']);
        $this->assertSame(25, $result['completion_percentage']);
    }

    public function test_progress_tracker_step_2_complete_when_has_preferences(): void
    {
        $user = $this->makeUser(profileComplete: true);
        $system = GameSystem::create(['name' => 'D&D', 'slug' => 'dnd-test']);
        $user->gameSystemPreferences()->attach($system->id, ['preference_type' => 'favorite']);

        $result = $this->service->computeProgressTracker($user);

        $this->assertTrue($result['steps'][1]['is_complete']);
        $this->assertSame(50, $result['completion_percentage']);

        $user->gameSystemPreferences()->detach();
    }

    public function test_progress_tracker_step_3_complete_when_has_participation(): void
    {
        $user = $this->makeUser(profileComplete: true);
        $system = GameSystem::create(['name' => 'D&D', 'slug' => 'dnd-test2']);
        $user->gameSystemPreferences()->attach($system->id, ['preference_type' => 'favorite']);

        // Create a game and participation
        $game = Game::create([
            'id' => (string) Str::uuid(),
            'owner_id' => $user->id,
            'game_system_id' => $system->id,
            'name' => 'Test Game',
            'description' => 'Test game description',
            'expected_duration' => 2.0,
            'language' => 'en',
            'location' => ['address' => 'Test Address', 'lat' => 52.0, 'lng' => 13.0],
            'status' => GameStatus::Scheduled->value,
            'date_time' => now()->addDays(1),
            'max_players' => 5,
        ]);

        // Create a second user to be the participant
        $otherUser = User::create([
            'name' => 'Other User',
            'email' => 'other-'.Str::random(8).'@test.com',
            'password' => bcrypt('password'),
        ]);

        GameParticipant::factory()->create([
            'game_id' => $game->id,
            'user_id' => $otherUser->id,
            'status' => ParticipantStatus::Pending->value,
        ]);

        $result = $this->service->computeProgressTracker($otherUser);

        $this->assertTrue($result['steps'][2]['is_complete']);

        // Cleanup
        $user->gameSystemPreferences()->detach();
    }

    public function test_progress_tracker_step_4_complete_when_attended_completed_game(): void
    {
        $owner = User::create([
            'name' => 'Game Owner',
            'email' => 'owner-'.Str::random(8).'@test.com',
            'password' => bcrypt('password'),
        ]);

        $player = $this->makeUser(profileComplete: true);
        $system = GameSystem::create(['name' => 'System X', 'slug' => 'sys-x-'.Str::random(8)]);
        $player->gameSystemPreferences()->attach($system->id, ['preference_type' => 'favorite']);

        $game = Game::create([
            'id' => (string) Str::uuid(),
            'owner_id' => $owner->id,
            'game_system_id' => $system->id,
            'name' => 'Completed Game',
            'description' => 'Completed game description',
            'expected_duration' => 3.0,
            'language' => 'en',
            'location' => ['address' => 'Test Address', 'lat' => 52.0, 'lng' => 13.0],
            'status' => GameStatus::Completed->value,
            'date_time' => now()->subDays(1),
            'max_players' => 5,
        ]);

        GameParticipant::factory()->create([
            'game_id' => $game->id,
            'user_id' => $player->id,
        ]);

        $result = $this->service->computeProgressTracker($player);

        $this->assertTrue($result['steps'][3]['is_complete']);
        $this->assertSame(100, $result['completion_percentage']);

        $player->gameSystemPreferences()->detach();
    }

    public function test_progress_tracker_returns_step_names_and_routes(): void
    {
        $user = $this->makeUser();

        $result = $this->service->computeProgressTracker($user);

        $this->assertSame('Profile', $result['steps'][0]['name']);
        $this->assertSame('profile.edit', $result['steps'][0]['route']);
        $this->assertSame('Preferences', $result['steps'][1]['name']);
        $this->assertSame('preferences.index', $result['steps'][1]['route']);
        $this->assertSame('Find a game', $result['steps'][2]['name']);
        $this->assertSame('games.index', $result['steps'][2]['route']);
        $this->assertSame('Attend Session', $result['steps'][3]['name']);
        $this->assertSame('games.index', $result['steps'][3]['route']);
    }

    // ── computeNearbyPeople ─────────────────────────────────────────────

    public function test_compute_nearby_people_returns_empty_when_no_candidates(): void
    {
        $user = $this->makeUser();

        // Use a geohash in the middle of the ocean
        $result = $this->service->computeNearbyPeople($user, 'zzzz');

        $this->assertCount(0, $result['people']);
        $this->assertSame(0, $result['total_nearby']);
    }

    public function test_compute_nearby_people_finds_nearby_users(): void
    {
        // A member whose home area is a Berlin hub
        $berlin = $this->makeHubAt(52.52, 13.405, 'Berlin');

        $nearbyUser = $this->makeMemberOn($berlin, [
            'name' => 'Nearby User',
        ]);

        $system = GameSystem::create(['name' => 'Nearby System', 'slug' => 'nearby-sys-'.Str::random(8)]);
        $nearbyUser->gameSystemPreferences()->attach($system->id, ['preference_type' => 'favorite']);

        $user = $this->makeUser();
        $user->gameSystemPreferences()->attach($system->id, ['preference_type' => 'favorite']);

        // Use the geohash for Berlin area
        $geohash4 = Geohash::tilePrefix(52.52, 13.405, 4);

        $result = $this->service->computeNearbyPeople($user, $geohash4);

        $this->assertGreaterThanOrEqual(1, $result['total_nearby']);
        $this->assertGreaterThanOrEqual(1, count($result['people']));

        // Find the nearby user in results
        $found = collect($result['people'])->first(fn ($p) => $p['id'] === $nearbyUser->id);
        $this->assertNotNull($found);
        $this->assertSame('Nearby User', $found['name']);
        $this->assertSame(1, $found['shared_systems_count']);

        // Cleanup
        $nearbyUser->gameSystemPreferences()->detach();
        $user->gameSystemPreferences()->detach();
    }

    public function test_compute_nearby_people_limits_to_six(): void
    {
        $crowded = $this->makeHubAt(50.0, 10.0, 'Crowded');

        // Create 8 nearby members
        for ($i = 0; $i < 8; $i++) {
            $this->makeMemberOn($crowded, [
                'name' => "Crowded User $i",
            ]);
        }

        $user = $this->makeUser();
        $geohash4 = Geohash::tilePrefix(50.0, 10.0, 4);

        $result = $this->service->computeNearbyPeople($user, $geohash4);

        $this->assertLessThanOrEqual(6, count($result['people']));
    }

    public function test_compute_nearby_people_ignores_the_residual_columns_of_a_deleted_hub(): void
    {
        // Two hubs at one point: one is deleted, which nulls its members'
        // home_city_id and leaves their tile and coordinates on the row. Only
        // the member whose hub survives is nearby.
        $geohash4 = Geohash::tilePrefix(52.52, 13.405, 4);
        $kept = $this->makeHubAt(52.52, 13.405, 'Kept Hub');
        $removed = $this->makeHubAt(52.52, 13.405, 'Removed Hub');

        $placed = $this->makeMemberOn($kept, ['name' => 'Still Placed']);
        $orphaned = $this->makeMemberOn($removed, ['name' => 'Hub Deleted']);
        $removed->delete();
        $orphaned->refresh();

        $this->assertNull($orphaned->home_city_id);
        $this->assertSame($geohash4, $orphaned->home_geohash_4, 'Fixture: the residual tile is in the queried tile');

        $result = $this->service->computeNearbyPeople($this->makeUser(), $geohash4);

        $ids = array_column($result['people'], 'id');
        $this->assertContains($placed->id, $ids);
        $this->assertNotContains($orphaned->id, $ids, 'A member without a hub has no position, residual columns or not');
    }

    public function test_compute_nearby_people_finds_a_member_just_across_the_tile_edge(): void
    {
        $viewer = $this->makeMemberOn($this->makeHubAt(52.52, 13.405, 'Home Hub'));
        $geohash4 = Geohash::tilePrefix(52.52, 13.405, 4);

        // 0.001° of latitude is about 110 m north of the tile's edge.
        $edge = Geohash::prefixBounds($geohash4)->maxLat;
        $across = $this->makeMemberOn($this->makeHubAt($edge + 0.001, 13.405, 'Across Hub'), [
            'name' => 'Across the Edge',
        ]);

        $this->assertNotSame($geohash4, $across->home_geohash_4, 'Fixture: the member is in the adjacent tile');

        $result = $this->service->computeNearbyPeople($viewer, $geohash4);

        $this->assertSame([$across->id], array_column($result['people'], 'id'), 'A member 110 m across the edge is nearby');
        $this->assertSame(1, $result['total_nearby']);
    }

    public function test_compute_nearby_people_keep_the_nearest_members_when_the_neighbourhood_has_more_members_than_the_candidate_limit(): void
    {
        $viewer = $this->makeMemberOn($this->makeHubAt(52.52, 13.405, 'Viewer Hub'));
        $geohash4 = Geohash::tilePrefix(52.52, 13.405, 4);

        // Fifty members across the northern edge fill the candidate limit of fifty.
        $farHub = $this->makeHubAt(52.70, 13.60, 'Far Hub');
        $farMembers = User::factory()->withHomeArea($farHub)->count(50)->create([
            'profile_complete' => true,
        ]);

        // Created last: without an order the limit cuts them. The nearest
        // shares a favourite system with the viewer, so taste alone would
        // rank them first.
        $system = GameSystem::create(['name' => 'Shared System', 'slug' => 'shared-sys-'.Str::random(8)]);
        $viewer->gameSystemPreferences()->attach($system->id, ['preference_type' => 'favorite']);
        $nearest = $this->makeMemberOn($this->makeHubAt(52.53, 13.405, 'Near Hub'), [
            'name' => 'Nearest Member',
        ]);
        $nearest->gameSystemPreferences()->attach($system->id, ['preference_type' => 'favorite']);

        $this->assertSame($geohash4, $nearest->home_geohash_4, 'Fixture: the nearest member shares the viewer\'s tile');
        $this->assertNotSame($geohash4, $farMembers->first()->home_geohash_4, 'Fixture: the far members are across the edge');

        $result = $this->service->computeNearbyPeople($viewer, $geohash4);

        $this->assertSame(50, $result['total_nearby']);
        $this->assertSame($nearest->id, $result['people'][0]['id'], 'The limit keeps the nearest members, and taste ranks the nearest first');
        $this->assertSame(1, $result['people'][0]['shared_systems_count']);
    }

    // ── computePreferenceWeightedMatches ────────────────────────────────

    public function test_compute_preference_matches_returns_empty_when_no_games(): void
    {
        $user = $this->makeUser();

        $result = $this->service->computePreferenceWeightedMatches($user, 'zzzz');

        $this->assertCount(0, $result['games']);
        $this->assertSame(0, $result['total_nearby']);
        $this->assertSame(0.0, $result['preference_match_rate']);
    }

    public function test_compute_preference_matches_returns_relevance_tags(): void
    {
        // This test creates a full integration scenario
        $location = Location::create([
            'name' => 'Match City',
            'city' => 'Match City',
            'latitude' => 51.0,
            'longitude' => 10.0,
            'geohash_4' => 'u1zz',
        ]);

        $system = GameSystem::create(['name' => 'Match System', 'slug' => 'match-sys-'.Str::random(8)]);

        $owner = User::create([
            'name' => 'Match Owner',
            'email' => 'match-owner-'.Str::random(8).'@test.com',
            'password' => bcrypt('password'),
        ]);

        $game = Game::create([
            'id' => (string) Str::uuid(),
            'owner_id' => $owner->id,
            'game_system_id' => $system->id,
            'name' => 'Match Test Game',
            'description' => 'Match test description',
            'expected_duration' => 2.5,
            'language' => 'en',
            'location' => ['address' => 'Match City', 'lat' => 51.0, 'lng' => 10.0],
            'status' => GameStatus::Scheduled->value,
            'date_time' => now()->addDays(5),
            'max_players' => 6,
            'location_id' => $location->id,
            'visibility' => 'public',
        ]);

        // The member's home area sits where the games are played
        $user = $this->makeMemberOn($this->makeHubAt(51.0, 10.0, 'User City'));
        $user->gameSystemPreferences()->attach($system->id, ['preference_type' => 'favorite']);

        $geohash4 = Geohash::tilePrefix(51.0, 10.0, 4);

        $result = $this->service->computePreferenceWeightedMatches($user, $geohash4);

        $this->assertGreaterThanOrEqual(1, count($result['games']));

        $matchedGame = collect($result['games'])->first(fn ($g) => $g['id'] === $game->id);
        $this->assertNotNull($matchedGame);
        $this->assertTrue($matchedGame['relevance_tags']['matches_your_taste']);
        // The distance is measured from the home coordinates: the venue and
        // the hub share a point, so it is zero rather than absent.
        $this->assertSame(0.0, $matchedGame['distance_km']);

        $user->gameSystemPreferences()->detach();
    }

    public function test_preference_matches_keep_the_nearest_game_when_the_neighbourhood_has_more_games_than_the_candidate_limit(): void
    {
        $viewer = $this->makeMemberOn($this->makeHubAt(52.52, 13.405, 'Viewer Hub'));
        $geohash4 = Geohash::tilePrefix(52.52, 13.405, 4);
        $owner = $this->makeUser();

        // Thirty games across the northern edge fill the candidate limit of thirty.
        $far = Location::factory()->create(['latitude' => 52.70, 'longitude' => 13.60]);
        Game::factory()->withoutGameSystems()->count(30)->create([
            'owner_id' => $owner->id,
            'location_id' => $far->id,
            'date_time' => now()->addDays(5),
            'max_players' => 6,
        ]);

        // Created last: without an order the limit cuts it.
        $near = Location::factory()->create(['latitude' => 52.53, 'longitude' => 13.405]);
        $nearest = Game::factory()->withoutGameSystems()->create([
            'owner_id' => $owner->id,
            'location_id' => $near->id,
            'date_time' => now()->addDays(5),
            'max_players' => 6,
        ]);

        $result = $this->service->computePreferenceWeightedMatches($viewer, $geohash4);

        $this->assertSame(30, $result['total_nearby']);
        $this->assertSame($nearest->id, $result['games'][0]['id'], 'The limit keeps the nearest games, and proximity ranks the nearest first');
    }

    // ── Scoring and relevance tags ──────────────────────────────────────

    public function test_preference_matches_scores_preferred_systems_higher(): void
    {
        $location = Location::create([
            'name' => 'Score City',
            'city' => 'Score City',
            'latitude' => 50.0,
            'longitude' => 10.0,
        ]);

        $preferredSystem = GameSystem::create(['name' => 'Preferred RPG', 'slug' => 'pref-rpg-'.Str::random(8)]);
        $otherSystem = GameSystem::create(['name' => 'Other RPG', 'slug' => 'other-rpg-'.Str::random(8)]);

        $owner = User::create([
            'name' => 'Score Owner',
            'email' => 'score-owner-'.Str::random(8).'@test.com',
            'password' => bcrypt('password'),
        ]);

        // Game matching preferred system
        $preferredGame = Game::create([
            'id' => (string) Str::uuid(),
            'owner_id' => $owner->id,
            'game_system_id' => $preferredSystem->id,
            'name' => 'Preferred System Game',
            'description' => 'Test game',
            'expected_duration' => 2.0,
            'language' => 'en',
            'location' => ['address' => 'Score City', 'lat' => 50.0, 'lng' => 10.0],
            'status' => GameStatus::Scheduled->value,
            'date_time' => now()->addDays(5),
            'max_players' => 6,
            'location_id' => $location->id,
            'visibility' => 'public',
        ]);

        // Game NOT matching preferred system
        $otherGame = Game::create([
            'id' => (string) Str::uuid(),
            'owner_id' => $owner->id,
            'game_system_id' => $otherSystem->id,
            'name' => 'Other System Game',
            'description' => 'Test game',
            'expected_duration' => 2.0,
            'language' => 'en',
            'location' => ['address' => 'Score City', 'lat' => 50.0, 'lng' => 10.0],
            'status' => GameStatus::Scheduled->value,
            'date_time' => now()->addDays(5),
            'max_players' => 6,
            'location_id' => $location->id,
            'visibility' => 'public',
        ]);

        // The member's home area sits where the games are played
        $user = $this->makeMemberOn($this->makeHubAt(50.0, 10.0, 'User City'));
        $user->gameSystemPreferences()->attach($preferredSystem->id, ['preference_type' => 'favorite']);

        $geohash4 = Geohash::tilePrefix(50.0, 10.0, 4);

        $result = $this->service->computePreferenceWeightedMatches($user, $geohash4);

        $this->assertGreaterThanOrEqual(2, count($result['games']));

        $preferredEntry = collect($result['games'])->first(fn ($g) => $g['id'] === $preferredGame->id);
        $otherEntry = collect($result['games'])->first(fn ($g) => $g['id'] === $otherGame->id);

        $this->assertNotNull($preferredEntry);
        $this->assertNotNull($otherEntry);
        $this->assertGreaterThan($otherEntry['score'], $preferredEntry['score'],
            'Game matching preferred system should score higher');

        $user->gameSystemPreferences()->detach();
    }

    public function test_preference_matches_assigns_popular_nearby_tag(): void
    {
        $location = Location::create([
            'name' => 'Popular City',
            'city' => 'Popular City',
            'latitude' => 51.0,
            'longitude' => 10.0,
        ]);

        $system = GameSystem::create(['name' => 'Pop System', 'slug' => 'pop-sys-'.Str::random(8)]);
        $owner = User::create([
            'name' => 'Pop Owner',
            'email' => 'pop-owner-'.Str::random(8).'@test.com',
            'password' => bcrypt('password'),
        ]);

        $game = Game::create([
            'id' => (string) Str::uuid(),
            'owner_id' => $owner->id,
            'game_system_id' => $system->id,
            'name' => 'Popular Game',
            'description' => 'Test',
            'expected_duration' => 2.0,
            'language' => 'en',
            'location' => ['address' => 'Popular City', 'lat' => 51.0, 'lng' => 10.0],
            'status' => GameStatus::Scheduled->value,
            'date_time' => now()->addDays(5),
            'max_players' => 8,
            'location_id' => $location->id,
            'visibility' => 'public',
        ]);

        // Add 3 approved participants to trigger popular_nearby
        for ($i = 0; $i < 3; $i++) {
            $participant = User::create([
                'name' => "Participant $i",
                'email' => "pop-part-{$i}-".Str::random(8).'@test.com',
                'password' => bcrypt('password'),
            ]);
            GameParticipant::factory()->create([
                'game_id' => $game->id,
                'user_id' => $participant->id,
            ]);
        }

        $user = $this->makeUser();
        $geohash4 = Geohash::tilePrefix(51.0, 10.0, 4);

        $result = $this->service->computePreferenceWeightedMatches($user, $geohash4);

        $gameResult = collect($result['games'])->first(fn ($g) => $g['id'] === $game->id);
        $this->assertNotNull($gameResult);
        $this->assertTrue($gameResult['relevance_tags']['popular_nearby'],
            'Game with 3+ participants should have popular_nearby tag');
    }

    public function test_preference_matches_assigns_filling_fast_tag(): void
    {
        $location = Location::create([
            'name' => 'Fill City',
            'city' => 'Fill City',
            'latitude' => 49.0,
            'longitude' => 10.0,
        ]);

        $system = GameSystem::create(['name' => 'Fill System', 'slug' => 'fill-sys-'.Str::random(8)]);
        $owner = User::create([
            'name' => 'Fill Owner',
            'email' => 'fill-owner-'.Str::random(8).'@test.com',
            'password' => bcrypt('password'),
        ]);

        // max_players = 5, add 3 approved participants → 1 spot left → filling_fast
        $game = Game::create([
            'id' => (string) Str::uuid(),
            'owner_id' => $owner->id,
            'game_system_id' => $system->id,
            'name' => 'Filling Game',
            'description' => 'Test',
            'expected_duration' => 2.0,
            'language' => 'en',
            'location' => ['address' => 'Fill City', 'lat' => 49.0, 'lng' => 10.0],
            'status' => GameStatus::Scheduled->value,
            'date_time' => now()->addDays(5),
            'max_players' => 5,
            'location_id' => $location->id,
            'visibility' => 'public',
        ]);

        for ($i = 0; $i < 4; $i++) {
            $participant = User::create([
                'name' => "Fill Part $i",
                'email' => "fill-part-{$i}-".Str::random(8).'@test.com',
                'password' => bcrypt('password'),
            ]);
            GameParticipant::factory()->create([
                'game_id' => $game->id,
                'user_id' => $participant->id,
            ]);
        }

        $user = $this->makeUser();
        $geohash4 = Geohash::tilePrefix(49.0, 10.0, 4);

        $result = $this->service->computePreferenceWeightedMatches($user, $geohash4);

        $gameResult = collect($result['games'])->first(fn ($g) => $g['id'] === $game->id);
        $this->assertNotNull($gameResult);
        $this->assertTrue($gameResult['relevance_tags']['filling_fast'],
            'Game at ≥70% capacity should have filling_fast tag');
    }

    public function test_preference_matches_assigns_starting_soon_tag(): void
    {
        $location = Location::create([
            'name' => 'Soon City',
            'city' => 'Soon City',
            'latitude' => 48.0,
            'longitude' => 10.0,
        ]);

        $system = GameSystem::create(['name' => 'Soon System', 'slug' => 'soon-sys-'.Str::random(8)]);
        $owner = User::create([
            'name' => 'Soon Owner',
            'email' => 'soon-owner-'.Str::random(8).'@test.com',
            'password' => bcrypt('password'),
        ]);

        // Game within 3 days → starting_soon
        $game = Game::create([
            'id' => (string) Str::uuid(),
            'owner_id' => $owner->id,
            'game_system_id' => $system->id,
            'name' => 'Starting Soon Game',
            'description' => 'Test',
            'expected_duration' => 2.0,
            'language' => 'en',
            'location' => ['address' => 'Soon City', 'lat' => 48.0, 'lng' => 10.0],
            'status' => GameStatus::Scheduled->value,
            'date_time' => now()->addDays(2),
            'max_players' => 6,
            'location_id' => $location->id,
            'visibility' => 'public',
        ]);

        $user = $this->makeUser();
        $geohash4 = Geohash::tilePrefix(48.0, 10.0, 4);

        $result = $this->service->computePreferenceWeightedMatches($user, $geohash4);

        $gameResult = collect($result['games'])->first(fn ($g) => $g['id'] === $game->id);
        $this->assertNotNull($gameResult);
        $this->assertTrue($gameResult['relevance_tags']['starting_soon'],
            'Game within 3 days should have starting_soon tag');
    }

    public function test_nearby_people_sorted_by_compatibility(): void
    {
        $compat = $this->makeHubAt(52.0, 13.0, 'Compat City');

        $system1 = GameSystem::create(['name' => 'Compat Sys 1', 'slug' => 'compat-sys1-'.Str::random(8)]);
        $system2 = GameSystem::create(['name' => 'Compat Sys 2', 'slug' => 'compat-sys2-'.Str::random(8)]);
        $system3 = GameSystem::create(['name' => 'Compat Sys 3', 'slug' => 'compat-sys3-'.Str::random(8)]);

        // Viewer likes system1, system2, system3
        $user = $this->makeUser();
        $user->gameSystemPreferences()->attach([
            $system1->id => ['preference_type' => 'favorite'],
            $system2->id => ['preference_type' => 'favorite'],
            $system3->id => ['preference_type' => 'favorite'],
        ]);

        // Candidate A: shares 3 systems (most compatible)
        $candidateA = $this->makeMemberOn($compat, ['name' => 'Three Shared']);
        $candidateA->gameSystemPreferences()->attach([
            $system1->id => ['preference_type' => 'favorite'],
            $system2->id => ['preference_type' => 'favorite'],
            $system3->id => ['preference_type' => 'favorite'],
        ]);

        // Candidate B: shares 1 system
        $candidateB = $this->makeMemberOn($compat, ['name' => 'One Shared']);
        $candidateB->gameSystemPreferences()->attach([
            $system1->id => ['preference_type' => 'favorite'],
        ]);

        $geohash4 = Geohash::tilePrefix(52.0, 13.0, 4);
        $result = $this->service->computeNearbyPeople($user, $geohash4);

        $this->assertGreaterThanOrEqual(2, count($result['people']));

        // Most compatible should come first
        $firstPerson = $result['people'][0];
        $this->assertSame('Three Shared', $firstPerson['name']);
        $this->assertSame(3, $firstPerson['shared_systems_count']);

        // Cleanup
        $user->gameSystemPreferences()->detach();
        $candidateA->gameSystemPreferences()->detach();
        $candidateB->gameSystemPreferences()->detach();
    }

    // ── Helpers ─────────────────────────────────────────────────────────

    private function makeUser(string $name = 'Test User', bool $profileComplete = false): User
    {
        $user = User::create([
            'name' => $name,
            'email' => Str::random(8).'@test.com',
            'password' => bcrypt('password'),
            'profile_complete' => $profileComplete,
        ]);

        return $user;
    }

    /**
     * A hub whose centroid is the given point: a member put on it is stored
     * at exactly that point, at the column's seven decimals.
     */
    private function makeHubAt(float $lat, float $lng, string $name): City
    {
        return City::factory()->canonical(['city' => $name, 'latitude' => $lat, 'longitude' => $lng])->create();
    }

    /**
     * A member with a complete profile whose home area is the given hub.
     */
    private function makeMemberOn(City $hub, array $attributes = []): User
    {
        return User::factory()->withHomeArea($hub)->create([
            'profile_complete' => true,
            ...$attributes,
        ]);
    }
}
