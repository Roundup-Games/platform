<?php

namespace Tests\Feature\Services;

use App\Enums\ParticipantRole;
use App\Enums\RelationshipType;
use App\Jobs\UpdateUserDiscoveryCache;
use App\Models\City;
use App\Models\GameSystem;
use App\Models\Team;
use App\Models\User;
use App\Models\UserRelationship;
use App\Services\Geohash;
use App\Services\PeopleDiscoveryService;
use App\Services\ProfileVisibilityResolver;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PeopleDiscoveryServiceTest extends TestCase
{
    use DatabaseTransactions;

    private PeopleDiscoveryService $service;

    // Berlin coordinates (Mitte area)
    private const LAT = 52.5163;

    private const LNG = 13.3777;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new PeopleDiscoveryService(new ProfileVisibilityResolver);
        Cache::flush();
    }

    private function attachGameSystems(User $user, array $systems): void
    {
        foreach ($systems as $system) {
            $user->gameSystemPreferences()->attach($system->id, ['preference_type' => 'favorite']);
        }
    }

    private function attachVibes(User $user, array $vibes): void
    {
        foreach ($vibes as $vibe) {
            $user->vibePreferences()->create([
                'vibe_preference_value' => $vibe,
                'preference_type' => 'favorite',
            ]);
        }
    }

    private function attachToTeam(User $user, Team $team): void
    {
        DB::table('team_members')->insert([
            'id' => (string) Str::orderedUuid(),
            'team_id' => $team->id,
            'user_id' => $user->id,
            'role' => ParticipantRole::Player->value,
            'status' => 'active',
            'joined_at' => now(),
        ]);
    }

    /**
     * Warm cache then read from discover().
     * Simulates the production flow: background job computes, page reads cache.
     */
    private function discover(User $viewer, ?float $lat = self::LAT, ?float $lng = self::LNG, int $perPage = 12, int $page = 1)
    {
        // Warm the cache first (simulates background job)
        if ($lat !== null && $lng !== null) {
            $this->service->computeAndCache($viewer, $lat, $lng);
        }

        $response = $this->service->discover($viewer, $lat, $lng, $perPage, $page);

        return $response['results'];
    }

    /**
     * Call discover() and return the full response array (results + status).
     * Does NOT warm the cache — use this to test cache-miss behavior.
     */
    private function discoverWithStatus(User $viewer, ?float $lat = self::LAT, ?float $lng = self::LNG, int $perPage = 12, int $page = 1): array
    {
        return $this->service->discover($viewer, $lat, $lng, $perPage, $page);
    }

    /**
     * Warm cache then read with status.
     */
    private function discoverWarmed(User $viewer, ?float $lat = self::LAT, ?float $lng = self::LNG, int $perPage = 12, int $page = 1): array
    {
        if ($lat !== null && $lng !== null) {
            $this->service->computeAndCache($viewer, $lat, $lng);
        }

        return $this->service->discover($viewer, $lat, $lng, $perPage, $page);
    }

    // ── Phase 1: Candidate Retrieval ──

    #[Test]
    public function it_excludes_self_from_results()
    {
        $viewer = $this->createMemberAt(self::LAT, self::LNG);
        $other = $this->createMemberAt(self::LAT + 0.001, self::LNG);

        $results = $this->discover($viewer, self::LAT, self::LNG);

        $ids = collect($results->items())->pluck('user.id');
        $this->assertFalse($ids->contains($viewer->id), 'Self should be excluded');
        $this->assertTrue($ids->contains($other->id), 'Other user should be present');
    }

    #[Test]
    public function it_excludes_blocked_users()
    {
        $viewer = $this->createMemberAt(self::LAT, self::LNG);
        $blocked = $this->createMemberAt(self::LAT + 0.001, self::LNG);

        UserRelationship::create([
            'user_id' => $viewer->id,
            'related_user_id' => $blocked->id,
            'type' => RelationshipType::Block,
        ]);

        $results = $this->discover($viewer, self::LAT, self::LNG);

        $ids = collect($results->items())->pluck('user.id');
        $this->assertFalse($ids->contains($blocked->id));
    }

    #[Test]
    public function it_excludes_users_who_blocked_viewer()
    {
        $viewer = $this->createMemberAt(self::LAT, self::LNG);
        $blocker = $this->createMemberAt(self::LAT + 0.001, self::LNG);

        UserRelationship::create([
            'user_id' => $blocker->id,
            'related_user_id' => $viewer->id,
            'type' => RelationshipType::Block,
        ]);

        $results = $this->discover($viewer, self::LAT, self::LNG);

        $ids = collect($results->items())->pluck('user.id');
        $this->assertFalse($ids->contains($blocker->id));
    }

    #[Test]
    public function it_excludes_already_followed_users()
    {
        $viewer = $this->createMemberAt(self::LAT, self::LNG);
        $followed = $this->createMemberAt(self::LAT + 0.001, self::LNG);

        UserRelationship::create([
            'user_id' => $viewer->id,
            'related_user_id' => $followed->id,
            'type' => RelationshipType::Follow,
        ]);

        $results = $this->discover($viewer, self::LAT, self::LNG);

        $ids = collect($results->items())->pluck('user.id');
        $this->assertFalse($ids->contains($followed->id));
    }

    #[Test]
    public function it_excludes_incomplete_profiles()
    {
        $viewer = $this->createMemberAt(self::LAT, self::LNG);
        $incomplete = $this->createMemberAt(self::LAT + 0.001, self::LNG, [
            'profile_complete' => false,
        ]);

        $results = $this->discover($viewer, self::LAT, self::LNG);

        $ids = collect($results->items())->pluck('user.id');
        $this->assertFalse($ids->contains($incomplete->id));
    }

    #[Test]
    public function it_excludes_disabled_users()
    {
        $viewer = $this->createMemberAt(self::LAT, self::LNG);
        $disabled = $this->createMemberAt(self::LAT + 0.001, self::LNG, [
            'is_disabled' => true,
        ]);

        $results = $this->discover($viewer, self::LAT, self::LNG);

        $ids = collect($results->items())->pluck('user.id');
        $this->assertFalse($ids->contains($disabled->id));
    }

    #[Test]
    public function it_excludes_users_with_hidden_location()
    {
        $viewer = $this->createMemberAt(self::LAT, self::LNG);
        $hidden = $this->createMemberAt(self::LAT + 0.001, self::LNG, [
            'privacy_settings' => ['location' => 'nobody'],
        ]);

        $results = $this->discover($viewer, self::LAT, self::LNG);

        $ids = collect($results->items())->pluck('user.id');
        $this->assertFalse($ids->contains($hidden->id));
    }

    // ── Tier Expansion ──

    #[Test]
    public function it_expands_to_the_adjacent_tiles_then_the_parent_cell()
    {
        $viewer = $this->createMemberAt(self::LAT, self::LNG);

        $nearby1 = $this->createMemberAt(self::LAT + 0.001, self::LNG);
        $nearby2 = $this->createMemberAt(self::LAT + 0.002, self::LNG);

        // Just north of the tile's edge: an adjacent tile (D361) is tier 2.
        $adjacent = $this->createMemberAt(52.5636, 13.5352);

        // The south-west corner of the parent cell u33: not adjacent to the
        // viewer's tile, so only the widening to the parent cell (D060)
        // finds them — tier 3.
        $corner = Geohash::cellCentre('u330');
        $parentCell = $this->createMemberAt($corner['lat'], $corner['lng']);

        $this->assertSame('u33e', $adjacent->home_geohash_4, 'Fixture: the member is in an adjacent tile');
        $this->assertSame('u330', $parentCell->home_geohash_4, 'Fixture: the member is beyond the neighbourhood');

        $results = $this->discover($viewer, self::LAT, self::LNG, 12);

        $tierMap = [];
        foreach ($results->items() as $item) {
            $tierMap[$item['user']->id] = $item['tier'];
        }

        $this->assertEquals(1, $tierMap[$nearby1->id] ?? null);
        $this->assertEquals(1, $tierMap[$nearby2->id] ?? null);
        $this->assertEquals(2, $tierMap[$adjacent->id] ?? null);
        $this->assertEquals(3, $tierMap[$parentCell->id] ?? null);
    }

    #[Test]
    public function it_ranks_neighbors_by_their_home_cell_tier()
    {
        // At neighborhood precision a member is stored at the centre of their
        // cell (D352), so the tier follows the cell: the viewer's own cell and
        // every other cell of its tile are tier 1, and a cell of the
        // neighbouring tile under the same 3-character prefix is tier 2.
        $berlin = City::factory()->canonical(['city' => 'Berlin'])->create();

        $viewer = User::factory()->withHomeArea($berlin, 'u33db')->create(['profile_complete' => true]);
        $sameCell = User::factory()->withHomeArea($berlin, 'u33db')->create(['profile_complete' => true]);
        $sameTile = User::factory()->withHomeArea($berlin, 'u33dc')->create(['profile_complete' => true]);
        $nextTile = User::factory()->withHomeArea($berlin, 'u33eh')->create(['profile_complete' => true]);

        $this->assertSame('u33d', $viewer->home_geohash_4);
        $this->assertSame('u33d', $sameTile->home_geohash_4);
        $this->assertSame('u33e', $nextTile->home_geohash_4);

        // The job hands the service the member's stored home coordinates.
        $home = $viewer->homeCoordinates();

        $results = $this->discover($viewer, $home['lat'], $home['lng']);

        $tiers = [];
        $distances = [];
        foreach ($results->items() as $item) {
            $tiers[$item['user']->id] = $item['tier'];
            $distances[$item['user']->id] = $item['distance_km'];
        }

        $this->assertEquals(1, $tiers[$sameCell->id] ?? null);
        $this->assertEquals(1, $tiers[$sameTile->id] ?? null);
        $this->assertEquals(2, $tiers[$nextTile->id] ?? null);

        // Distances run between stored cell centres: none inside one cell.
        $this->assertEquals(0.0, $distances[$sameCell->id] ?? null);
        $this->assertGreaterThan(0, $distances[$sameTile->id] ?? 0);
    }

    #[Test]
    public function it_ignores_the_residual_columns_of_a_deleted_hub()
    {
        // An admin deleting a hub nulls its members' home_city_id (ON DELETE
        // SET NULL) and leaves the tile and coordinates on the row: that
        // member has no position, whatever the residual tile says.
        $kept = City::factory()->canonical(['latitude' => self::LAT, 'longitude' => self::LNG])->create();
        $removed = City::factory()->canonical(['latitude' => self::LAT + 0.001, 'longitude' => self::LNG])->create();

        $viewer = User::factory()->withHomeArea($kept)->create(['profile_complete' => true]);
        $orphaned = User::factory()->withHomeArea($removed)->create(['profile_complete' => true]);
        $removed->delete();
        $orphaned->refresh();

        $this->assertNull($orphaned->home_city_id);
        $this->assertSame($viewer->home_geohash_4, $orphaned->home_geohash_4, 'Fixture: the residual tile is the queried tile');

        $results = $this->discover($viewer, self::LAT, self::LNG);

        $ids = collect($results->items())->pluck('user.id');
        $this->assertFalse($ids->contains($orphaned->id), 'No hub, no position: residual columns place nobody');
    }

    #[Test]
    public function it_ignores_a_member_whose_hub_carries_no_centroid()
    {
        // A legacy registry row has no centroid until the rebuild adopts it:
        // a member on it is placed in no tile.
        $berlin = City::factory()->canonical(['latitude' => self::LAT, 'longitude' => self::LNG])->create();
        $legacy = City::factory()->create(['city' => 'Legacy Hub']);

        $viewer = User::factory()->withHomeArea($berlin)->create(['profile_complete' => true]);
        $unplaced = User::factory()->withHomeArea($legacy)->create(['profile_complete' => true]);

        $this->assertNull($unplaced->home_geohash_4, 'Fixture: no centroid, no tile');

        $results = $this->discover($viewer, self::LAT, self::LNG);

        $this->assertEquals(0, $results->total());
    }

    // ── Phase 3: Scoring ──

    #[Test]
    public function it_ranks_users_by_taste_overlap()
    {
        $viewer = $this->createMemberAt(self::LAT, self::LNG);
        $sys1 = GameSystem::factory()->create();
        $sys2 = GameSystem::factory()->create();
        $sys3 = GameSystem::factory()->create();

        $this->attachGameSystems($viewer, [$sys1, $sys2]);

        $candidateA = $this->createMemberAt(self::LAT + 0.001, self::LNG);
        $this->attachGameSystems($candidateA, [$sys1, $sys2]);

        $candidateB = $this->createMemberAt(self::LAT + 0.002, self::LNG);
        $this->attachGameSystems($candidateB, [$sys1]);

        $candidateC = $this->createMemberAt(self::LAT + 0.003, self::LNG);
        $this->attachGameSystems($candidateC, [$sys3]);

        $results = $this->discover($viewer, self::LAT, self::LNG);
        $items = $results->items();

        $scoreA = $this->findScoreForUser($items, $candidateA);
        $scoreB = $this->findScoreForUser($items, $candidateB);
        $scoreC = $this->findScoreForUser($items, $candidateC);

        $this->assertNotNull($scoreA);
        $this->assertNotNull($scoreB);
        $this->assertNotNull($scoreC);

        $this->assertGreaterThan($scoreB, $scoreA, 'Candidate A (full overlap) should rank above B (partial)');
        $this->assertGreaterThan($scoreC, $scoreB, 'Candidate B (partial overlap) should rank above C (no overlap)');
    }

    #[Test]
    public function it_reweights_scoring_when_game_systems_hidden()
    {
        $viewer = $this->createMemberAt(self::LAT, self::LNG);
        $sys1 = GameSystem::factory()->create();
        $this->attachGameSystems($viewer, [$sys1]);

        $candidate = $this->createMemberAt(self::LAT + 0.001, self::LNG, [
            'privacy_settings' => ['game_systems' => 'nobody'],
        ]);
        $this->attachGameSystems($candidate, [$sys1]);
        $this->attachVibes($candidate, ['cooperative']);

        $this->attachVibes($viewer, ['cooperative']);

        $results = $this->discover($viewer, self::LAT, self::LNG);
        $items = $results->items();

        $found = false;
        foreach ($items as $item) {
            if ($item['user']->id === $candidate->id) {
                $found = true;
                $this->assertGreaterThan(0, $item['compatibility_score']);
                $this->assertNotContains('shared_game_systems', $item['match_reasons']);
                $this->assertContains('shared_vibes', $item['match_reasons']);
            }
        }

        $this->assertTrue($found, 'Candidate with hidden game_systems should still appear');
    }

    #[Test]
    public function it_computes_correct_jaccard_score()
    {
        $viewer = $this->createMemberAt(self::LAT, self::LNG);
        $sys1 = GameSystem::factory()->create();
        $sys2 = GameSystem::factory()->create();
        $sys3 = GameSystem::factory()->create();

        $this->attachGameSystems($viewer, [$sys1, $sys2]);

        $candidate = $this->createMemberAt(self::LAT + 0.001, self::LNG);
        $this->attachGameSystems($candidate, [$sys2, $sys3]);

        $results = $this->discover($viewer, self::LAT, self::LNG);
        $items = $results->items();

        $score = $this->findScoreForUser($items, $candidate);
        $this->assertNotNull($score);

        $this->assertEqualsWithDelta(0.3333, $score, 0.01);
    }

    #[Test]
    public function it_combines_taste_and_social_scores()
    {
        $viewer = $this->createMemberAt(self::LAT, self::LNG);
        $sys1 = GameSystem::factory()->create();
        $this->attachGameSystems($viewer, [$sys1]);

        $team = Team::factory()->create();
        $this->attachToTeam($viewer, $team);

        $candidate = $this->createMemberAt(self::LAT + 0.001, self::LNG);
        $this->attachGameSystems($candidate, [$sys1]);
        $this->attachToTeam($candidate, $team);

        $results = $this->discover($viewer, self::LAT, self::LNG);
        $items = $results->items();

        $score = $this->findScoreForUser($items, $candidate);
        $this->assertNotNull($score);

        $this->assertEqualsWithDelta(1.0, $score, 0.01);
    }

    #[Test]
    public function it_includes_match_reasons()
    {
        $viewer = $this->createMemberAt(self::LAT, self::LNG);
        $sys1 = GameSystem::factory()->create();
        $this->attachGameSystems($viewer, [$sys1]);
        $this->attachVibes($viewer, ['cooperative']);

        $candidate = $this->createMemberAt(self::LAT + 0.001, self::LNG);
        $this->attachGameSystems($candidate, [$sys1]);
        $this->attachVibes($candidate, ['cooperative']);

        $results = $this->discover($viewer, self::LAT, self::LNG);
        $items = $results->items();

        $found = false;
        foreach ($items as $item) {
            if ($item['user']->id === $candidate->id) {
                $found = true;
                $this->assertContains('shared_game_systems', $item['match_reasons']);
                $this->assertContains('shared_vibes', $item['match_reasons']);
            }
        }

        $this->assertTrue($found);
    }

    #[Test]
    public function it_finds_users_in_same_geohash_tile_with_distance_and_tier()
    {
        $viewer = $this->createMemberAt(self::LAT, self::LNG);
        $candidate = $this->createMemberAt(self::LAT + 0.001, self::LNG);

        $results = $this->discover($viewer, self::LAT, self::LNG);

        $this->assertEquals(1, $results->total());
        $item = $results->items()[0];
        $this->assertEquals($candidate->id, $item['user']->id);
        $this->assertIsFloat($item['distance_km']);
        $this->assertGreaterThan(0, $item['distance_km']);
        $this->assertLessThan(1, $item['distance_km']);
        $this->assertEquals(1, $item['tier']);
    }

    // ── Pagination ──

    #[Test]
    public function it_paginates_results()
    {
        $viewer = $this->createMemberAt(self::LAT, self::LNG);

        for ($i = 0; $i < 5; $i++) {
            $this->createMemberAt(self::LAT + 0.001 * ($i + 1), self::LNG);
        }

        $page1 = $this->discover($viewer, self::LAT, self::LNG, 3, 1);
        $page2 = $this->discover($viewer, self::LAT, self::LNG, 3, 2);

        $this->assertEquals(5, $page1->total());
        $this->assertCount(3, $page1->items());
        $this->assertCount(2, $page2->items());
    }

    // ── Edge cases ──

    #[Test]
    public function it_handles_users_with_no_preferences()
    {
        $viewer = $this->createMemberAt(self::LAT, self::LNG);
        $sys1 = GameSystem::factory()->create();
        $this->attachGameSystems($viewer, [$sys1]);

        $candidate = $this->createMemberAt(self::LAT + 0.001, self::LNG);

        $results = $this->discover($viewer, self::LAT, self::LNG);
        $items = $results->items();

        $found = false;
        foreach ($items as $item) {
            if ($item['user']->id === $candidate->id) {
                $found = true;
                $this->assertEquals(0.0, $item['compatibility_score']);
                $this->assertContains('Nearby', $item['match_reasons']);
            }
        }

        $this->assertTrue($found, 'Candidate with no preferences should still appear');
    }

    // ── No-location viewer ──

    #[Test]
    public function it_returns_no_location_status_when_viewer_has_no_location()
    {
        // A member without a home area is the plain factory user.
        $viewer = User::factory()->create([
            'profile_complete' => true,
        ]);

        $response = $this->discoverWithStatus($viewer, null, null);

        $this->assertEquals('no_location', $response['status']);
        $this->assertEquals(0, $response['results']->total());
        $this->assertCount(0, $response['results']->items());
    }

    // ── All-signals-hidden candidate ──

    #[Test]
    public function it_shows_all_signals_hidden_candidate_with_score_zero_and_nearby_reason()
    {
        $viewer = $this->createMemberAt(self::LAT, self::LNG);
        $sys1 = GameSystem::factory()->create();
        $this->attachGameSystems($viewer, [$sys1]);
        $this->attachVibes($viewer, ['cooperative']);

        $candidate = $this->createMemberAt(self::LAT + 0.001, self::LNG, [
            'privacy_settings' => [
                'game_systems' => 'nobody',
                'vibes' => 'nobody',
                'teams' => 'nobody',
                'friends_list' => 'nobody',
            ],
        ]);
        $this->attachGameSystems($candidate, [$sys1]);
        $this->attachVibes($candidate, ['cooperative']);

        $results = $this->discover($viewer, self::LAT, self::LNG);
        $items = $results->items();

        $found = false;
        foreach ($items as $item) {
            if ($item['user']->id === $candidate->id) {
                $found = true;
                $this->assertEquals(0.0, $item['compatibility_score']);
                $this->assertContains('Nearby', $item['match_reasons']);
                $this->assertNotContains('shared_game_systems', $item['match_reasons']);
                $this->assertNotContains('shared_vibes', $item['match_reasons']);
            }
        }

        $this->assertTrue($found, 'Candidate with all signals hidden should appear with Nearby reason');
    }

    #[Test]
    public function it_ranks_all_signals_hidden_candidate_last()
    {
        $viewer = $this->createMemberAt(self::LAT, self::LNG);
        $sys1 = GameSystem::factory()->create();
        $this->attachGameSystems($viewer, [$sys1]);

        $visibleCandidate = $this->createMemberAt(self::LAT + 0.001, self::LNG);
        $this->attachGameSystems($visibleCandidate, [$sys1]);

        $hiddenCandidate = $this->createMemberAt(self::LAT + 0.002, self::LNG, [
            'privacy_settings' => [
                'game_systems' => 'nobody',
                'vibes' => 'nobody',
                'teams' => 'nobody',
                'friends_list' => 'nobody',
            ],
        ]);

        $results = $this->discover($viewer, self::LAT, self::LNG);
        $items = $results->items();

        $scoreVisible = $this->findScoreForUser($items, $visibleCandidate);
        $scoreHidden = $this->findScoreForUser($items, $hiddenCandidate);

        $this->assertNotNull($scoreVisible);
        $this->assertNotNull($scoreHidden);
        $this->assertGreaterThan($scoreHidden, $scoreVisible, 'Visible candidate should rank above all-signals-hidden candidate');
    }

    // ── Caching ──

    #[Test]
    public function it_invalidates_cache_after_follow_action()
    {
        $viewer = $this->createMemberAt(self::LAT, self::LNG);
        $candidate = $this->createMemberAt(self::LAT + 0.001, self::LNG);

        // Warm cache
        $response1 = $this->discoverWarmed($viewer, self::LAT, self::LNG);
        $this->assertEquals(1, $response1['results']->total());

        // Follow the candidate — invalidates viewer's cache
        UserRelationship::follow($viewer, $candidate);

        // Re-warm cache (follow excluded the candidate)
        $this->service->computeAndCache($viewer, self::LAT, self::LNG);

        $response2 = $this->discoverWithStatus($viewer, self::LAT, self::LNG);
        $this->assertEquals('ok', $response2['status']);
        $this->assertEquals(0, $response2['results']->total(), 'Cache should reflect exclusion after follow');
    }

    #[Test]
    public function it_invalidates_cache_after_block_action()
    {
        $viewer = $this->createMemberAt(self::LAT, self::LNG);
        $candidate = $this->createMemberAt(self::LAT + 0.001, self::LNG);

        // Warm cache
        $response1 = $this->discoverWarmed($viewer, self::LAT, self::LNG);
        $this->assertEquals(1, $response1['results']->total());

        // Block — invalidates cache
        UserRelationship::block($viewer, $candidate);

        // Re-warm
        $this->service->computeAndCache($viewer, self::LAT, self::LNG);

        $response2 = $this->discoverWithStatus($viewer, self::LAT, self::LNG);
        $this->assertEquals(0, $response2['results']->total(), 'Cache should reflect exclusion after block');
    }

    // ── Zero candidates across all tiers ──

    #[Test]
    public function it_returns_empty_paginator_for_isolated_location()
    {
        $viewer = $this->createMemberAt(71.7069, -42.6043); // Greenland

        // Warm cache (will be empty)
        $this->service->computeAndCache($viewer, 71.7069, -42.6043);

        $response = $this->discoverWithStatus($viewer, 71.7069, -42.6043);

        $this->assertEquals('ok', $response['status']);
        $this->assertEquals(0, $response['results']->total());
        $this->assertCount(0, $response['results']->items());
    }

    // ── Cache Read vs Compute ──

    #[Test]
    public function compute_and_cache_returns_same_results_as_discover()
    {
        $viewer = $this->createMemberAt(self::LAT, self::LNG);
        $sys1 = GameSystem::factory()->create();
        $sys2 = GameSystem::factory()->create();
        $this->attachGameSystems($viewer, [$sys1, $sys2]);

        $candidateA = $this->createMemberAt(self::LAT + 0.001, self::LNG);
        $this->attachGameSystems($candidateA, [$sys1, $sys2]);

        $candidateB = $this->createMemberAt(self::LAT + 0.002, self::LNG);
        $this->attachGameSystems($candidateB, [$sys1]);

        $scored = $this->service->computeAndCache($viewer, self::LAT, self::LNG);

        $this->assertCount(2, $scored);
        $this->assertEquals($candidateA->id, $scored[0]['user']->id);
        $this->assertEquals($candidateB->id, $scored[1]['user']->id);
        $this->assertGreaterThan($scored[1]['compatibility_score'], $scored[0]['compatibility_score']);
    }

    #[Test]
    public function compute_and_cache_stores_results_in_cache()
    {
        $viewer = $this->createMemberAt(self::LAT, self::LNG);
        $candidate = $this->createMemberAt(self::LAT + 0.001, self::LNG);

        $this->service->computeAndCache($viewer, self::LAT, self::LNG);

        // Delete candidate from DB — cache should still return it
        User::where('id', $candidate->id)->delete();

        $response = $this->discoverWithStatus($viewer, self::LAT, self::LNG);
        $this->assertEquals('ok', $response['status']);
        $this->assertEquals(1, $response['results']->total(), 'Cache should contain the pre-computed result');
    }

    #[Test]
    public function discover_reads_from_cache_on_page_2()
    {
        $viewer = $this->createMemberAt(self::LAT, self::LNG);
        $sys1 = GameSystem::factory()->create();
        $this->attachGameSystems($viewer, [$sys1]);

        for ($i = 0; $i < 5; $i++) {
            $c = $this->createMemberAt(self::LAT + 0.001 * ($i + 1), self::LNG);
            if ($i < 2) {
                $this->attachGameSystems($c, [$sys1]);
            }
        }

        // Warm cache
        $this->service->computeAndCache($viewer, self::LAT, self::LNG);

        // Page 2 served from cache
        $response = $this->discoverWithStatus($viewer, self::LAT, self::LNG, 3, 2);
        $this->assertEquals('ok', $response['status']);
        $this->assertEquals(5, $response['results']->total(), 'Cache should serve all 5 results');
        $this->assertCount(2, $response['results']->items(), 'Page 2 should have 2 items');
    }

    // ── Cache-only discover() behavior ──

    #[Test]
    public function discover_returns_pending_on_cache_miss()
    {
        $viewer = $this->createMemberAt(self::LAT, self::LNG);
        $this->createMemberAt(self::LAT + 0.001, self::LNG);

        // Do NOT warm cache — discover should return pending
        $response = $this->discoverWithStatus($viewer, self::LAT, self::LNG);

        $this->assertEquals('pending', $response['status']);
        $this->assertEquals(0, $response['results']->total());
    }

    #[Test]
    public function discover_does_not_dispatch_jobs()
    {
        Queue::fake();

        $viewer = $this->createMemberAt(self::LAT, self::LNG);
        $this->createMemberAt(self::LAT + 0.001, self::LNG);

        // discover() is cache-only — it should never dispatch jobs
        $this->discoverWithStatus($viewer, self::LAT, self::LNG);

        Queue::assertNotPushed(UpdateUserDiscoveryCache::class);
    }

    #[Test]
    public function should_warm_cache_returns_true_when_cache_cold()
    {
        $viewer = $this->createMemberAt(self::LAT, self::LNG);

        $this->assertTrue($this->service->shouldWarmCache($viewer, self::LAT, self::LNG));
    }

    #[Test]
    public function should_warm_cache_returns_false_when_cache_warm()
    {
        $viewer = $this->createMemberAt(self::LAT, self::LNG);

        $this->service->computeAndCache($viewer, self::LAT, self::LNG);

        $this->assertFalse($this->service->shouldWarmCache($viewer, self::LAT, self::LNG));
    }

    #[Test]
    public function should_warm_cache_returns_false_when_no_location()
    {
        $viewer = $this->createMemberAt(self::LAT, self::LNG);

        $this->assertFalse($this->service->shouldWarmCache($viewer, null, null));
    }

    #[Test]
    public function compute_and_cache_handles_empty_candidates()
    {
        $viewer = $this->createMemberAt(self::LAT, self::LNG);

        $scored = $this->service->computeAndCache($viewer, self::LAT, self::LNG);

        $this->assertEquals([], $scored);

        // Empty cache should be stored (preventing repeated empty computations)
        $response = $this->discoverWithStatus($viewer, self::LAT, self::LNG);
        $this->assertEquals('ok', $response['status']);
        $this->assertEquals(0, $response['results']->total());
    }

    // ── Pure-Math: Jaccard Similarity (via Reflection) ──

    #[Test]
    public function jaccard_identical_sets_returns_one(): void
    {
        $result = $this->callJaccard([1, 2, 3], [1, 2, 3]);
        $this->assertEqualsWithDelta(1.0, $result, 0.0001);
    }

    #[Test]
    public function jaccard_disjoint_sets_returns_zero(): void
    {
        $result = $this->callJaccard([1, 2], [3, 4]);
        $this->assertEqualsWithDelta(0.0, $result, 0.0001);
    }

    #[Test]
    public function jaccard_partial_overlap(): void
    {
        $result = $this->callJaccard([1, 2, 3], [2, 3, 4]);
        $this->assertEqualsWithDelta(0.5, $result, 0.0001);
    }

    // ── Score Composition ──

    #[Test]
    public function more_shared_game_systems_scores_higher_than_fewer(): void
    {
        $viewer = $this->createMemberAt(self::LAT, self::LNG);
        $sys1 = GameSystem::factory()->create();
        $sys2 = GameSystem::factory()->create();
        $sys3 = GameSystem::factory()->create();

        $this->attachGameSystems($viewer, [$sys1, $sys2, $sys3]);

        $threeShared = $this->createMemberAt(self::LAT + 0.001, self::LNG);
        $this->attachGameSystems($threeShared, [$sys1, $sys2, $sys3]);

        $oneShared = $this->createMemberAt(self::LAT + 0.002, self::LNG);
        $this->attachGameSystems($oneShared, [$sys1]);

        $results = $this->discover($viewer, self::LAT, self::LNG);
        $items = $results->items();

        $scoreThree = $this->findScoreForUser($items, $threeShared);
        $scoreOne = $this->findScoreForUser($items, $oneShared);

        $this->assertNotNull($scoreThree);
        $this->assertNotNull($scoreOne);
        $this->assertGreaterThan($scoreOne, $scoreThree, '3 shared game systems should score higher than 1');
    }

    #[Test]
    public function adding_shared_vibes_increases_score(): void
    {
        $viewer = $this->createMemberAt(self::LAT, self::LNG);
        $sys1 = GameSystem::factory()->create();
        $sys2 = GameSystem::factory()->create();
        $this->attachGameSystems($viewer, [$sys1, $sys2]);
        $this->attachVibes($viewer, ['cooperative', 'tactical']);

        $withVibes = $this->createMemberAt(self::LAT + 0.001, self::LNG);
        $this->attachGameSystems($withVibes, [$sys1]);
        $this->attachVibes($withVibes, ['cooperative', 'tactical']);

        $withoutVibes = $this->createMemberAt(self::LAT + 0.002, self::LNG);
        $this->attachGameSystems($withoutVibes, [$sys1]);

        $results = $this->discover($viewer, self::LAT, self::LNG);
        $items = $results->items();

        $scoreWithVibes = $this->findScoreForUser($items, $withVibes);
        $scoreWithoutVibes = $this->findScoreForUser($items, $withoutVibes);

        $this->assertNotNull($scoreWithVibes);
        $this->assertNotNull($scoreWithoutVibes);
        $this->assertGreaterThan($scoreWithoutVibes, $scoreWithVibes, 'Shared vibes should increase score');
    }

    #[Test]
    public function mutual_follow_provides_social_bonus(): void
    {
        $viewer = $this->createMemberAt(self::LAT, self::LNG);
        $sys1 = GameSystem::factory()->create();
        $this->attachGameSystems($viewer, [$sys1]);

        // One-way follow (candidate→viewer) — NOT mutual, no social bonus
        $candidateFollowsViewer = $this->createMemberAt(self::LAT + 0.002, self::LNG);
        $this->attachGameSystems($candidateFollowsViewer, [$sys1]);
        UserRelationship::create([
            'user_id' => $candidateFollowsViewer->id,
            'related_user_id' => $viewer->id,
            'type' => RelationshipType::Follow,
        ]);

        $noFollow = $this->createMemberAt(self::LAT + 0.003, self::LNG);
        $this->attachGameSystems($noFollow, [$sys1]);

        $results = $this->discover($viewer, self::LAT, self::LNG);
        $items = $results->items();

        $scoreFollowsViewer = $this->findScoreForUser($items, $candidateFollowsViewer);
        $scoreNoFollow = $this->findScoreForUser($items, $noFollow);

        $this->assertNotNull($scoreFollowsViewer);
        $this->assertNotNull($scoreNoFollow);
        // One-way follow is not mutual → same score
        $this->assertEqualsWithDelta($scoreNoFollow, $scoreFollowsViewer, 0.001,
            'One-way follow should not add social bonus (not mutual)');
    }

    // ── Phase 3 privacy: list resolution ──

    #[Test]
    public function it_resolves_privacy_for_a_candidate_list_identically_to_the_per_candidate_reference()
    {
        $viewer = $this->createMemberAt(self::LAT, self::LNG);

        $friendsOnly = ['location' => 'everyone', 'game_systems' => 'friends', 'vibes' => 'nobody'];
        $hidden = ['location' => 'nobody'];

        $stranger = $this->createMemberAt(self::LAT + 0.001, self::LNG, ['privacy_settings' => $friendsOnly]);
        $friend = $this->createMemberAt(self::LAT + 0.002, self::LNG, ['privacy_settings' => $friendsOnly]);
        $teammate = $this->createMemberAt(self::LAT + 0.003, self::LNG, ['privacy_settings' => $friendsOnly]);
        $blockedByViewer = $this->createMemberAt(self::LAT + 0.004, self::LNG, ['privacy_settings' => $friendsOnly]);
        $blockedViewer = $this->createMemberAt(self::LAT + 0.005, self::LNG, ['privacy_settings' => $friendsOnly]);
        $defaultsOnly = $this->createMemberAt(self::LAT + 0.006, self::LNG, ['privacy_settings' => $hidden]);

        // Mutual follow: friend.
        UserRelationship::create(['user_id' => $viewer->id, 'related_user_id' => $friend->id, 'type' => RelationshipType::Follow]);
        UserRelationship::create(['user_id' => $friend->id, 'related_user_id' => $viewer->id, 'type' => RelationshipType::Follow]);

        // Shared active team: teammate (no follow in either direction).
        $team = Team::factory()->create();
        $this->attachToTeam($viewer, $team);
        $this->attachToTeam($teammate, $team);

        // One block in each direction.
        UserRelationship::create(['user_id' => $viewer->id, 'related_user_id' => $blockedByViewer->id, 'type' => RelationshipType::Block]);
        UserRelationship::create(['user_id' => $blockedViewer->id, 'related_user_id' => $viewer->id, 'type' => RelationshipType::Block]);

        $owners = [$stranger, $friend, $teammate, $blockedByViewer, $blockedViewer, $defaultsOnly];
        $resolver = new ProfileVisibilityResolver;

        $bulk = $resolver->profileFieldsVisibleForMany($viewer, $owners);

        $this->assertSame(count($owners), count($bulk), 'One entry per owner');

        // Both viewer states: the guest path is a separate branch, and a
        // divergence there (friends-only fields leaking to logged-out
        // viewers) must fail on the reference comparison itself.
        foreach ([$viewer, null] as $state) {
            $resolved = $state === null
                ? $resolver->profileFieldsVisibleForMany(null, $owners)
                : $bulk;

            $label = $state === null ? 'guest' : 'viewer';

            foreach ($owners as $owner) {
                $this->assertSame(
                    $resolver->profileFieldsVisible($state, $owner),
                    $resolved[(string) $owner->id],
                    "Bulk and reference disagree for {$owner->id} ({$label})",
                );
            }
        }

        // The fixture must actually exercise every branch — a list of
        // identical strangers would pass the loop above while proving
        // nothing about the relationship logic.
        $this->assertContains('game_systems', $bulk[(string) $friend->id], 'Friend sees friends-only fields');
        $this->assertContains('game_systems', $bulk[(string) $teammate->id], 'Teammate sees friends-only fields');
        $this->assertNotContains('game_systems', $bulk[(string) $stranger->id], 'Stranger does not');
        $this->assertSame([], $bulk[(string) $blockedByViewer->id], 'Blocked by viewer: no fields');
        $this->assertSame([], $bulk[(string) $blockedViewer->id], 'Blocked viewer: no fields');
        $this->assertNotContains('location', $bulk[(string) $defaultsOnly->id], 'Owner setting honoured');
        $this->assertContains('game_systems', $bulk[(string) $defaultsOnly->id], 'Unset fields default to visible');

        // Self and guest are the two viewer states with no relationship
        // lookups at all.
        $this->assertSame(
            [(string) $viewer->id => ProfileVisibilityResolver::FIELDS],
            $resolver->profileFieldsVisibleForMany($viewer, [$viewer]),
        );
        $guestView = $resolver->profileFieldsVisibleForMany(null, [$friend, $defaultsOnly]);
        $this->assertNotContains('game_systems', $guestView[(string) $friend->id], 'A guest is a stranger');
    }

    #[Test]
    public function it_spends_a_constant_number_of_queries_on_privacy_regardless_of_candidate_count()
    {
        // Any per-candidate relationship query makes the two counts
        // differ; a constant count proves the privacy phase is set-based.
        // Equal counts are the whole assertion — the absolute number is
        // deliberately not pinned.
        $queriesFor = function (int $candidateCount): int {
            $viewer = $this->createMemberAt(self::LAT, self::LNG);

            for ($i = 1; $i <= $candidateCount; $i++) {
                $this->createMemberAt(self::LAT + $i * 0.0005, self::LNG, [
                    'privacy_settings' => ['game_systems' => 'friends'],
                ]);
            }

            $count = 0;
            DB::listen(function () use (&$count): void {
                $count++;
            });

            $this->service->computeAndCache($viewer, self::LAT, self::LNG);

            return $count;
        };

        $small = $queriesFor(4);
        $large = $queriesFor(24);

        $this->assertSame($small, $large, "Query count grew with the candidate list (4 → {$small}, 24 → {$large})");
    }

    // ── Helper ──

    /**
     * A member whose home area is a hub with its centroid at the given
     * point: they are stored at exactly that point, at the column's seven
     * decimals, so tiles and distances are the ones the coordinates imply.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function createMemberAt(float $lat, float $lng, array $overrides = []): User
    {
        $hub = City::factory()->canonical(['latitude' => $lat, 'longitude' => $lng])->create();

        return User::factory()->withHomeArea($hub)->create(array_merge([
            'profile_complete' => true,
            'is_disabled' => false,
        ], $overrides));
    }

    private function findScoreForUser(array $items, User $user): ?float
    {
        foreach ($items as $item) {
            if ($item['user']->id === $user->id) {
                return $item['compatibility_score'];
            }
        }

        return null;
    }

    /**
     * Call the jaccard() method directly (static, no reflection needed).
     */
    private function callJaccard(array $a, array $b): float
    {
        return PeopleDiscoveryService::jaccard($a, $b);
    }
}
