<?php

namespace App\Services;

use App\Enums\GameStatus;
use App\Enums\ParticipantStatus;
use App\Models\Game;
use App\Models\GameParticipant;
use App\Models\GameSystem;
use App\Models\User;
use App\Services\Concerns\DashboardFormatting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Computer for newcomer-mode Dashboard sections.
 *
 * Provides the compute methods behind the newcomer_welcome, progress_tracker,
 * nearby_people, and newcomer_matches Dashboard sections. These are pure
 * SQL→array computers — the cache lifecycle (read/write/invalidate/warm) is
 * owned entirely by {@see DashboardCacheService}, which calls these methods
 * via its section registry. This service holds NO cache dependency.
 */
class DashboardNewcomerService
{
    use DashboardFormatting;

    /** @var array<string, array<int, mixed>> Memoized exclusion lists per user to avoid redundant queries */
    private array $excludedGameIdsCache = [];

    // ── Compute methods (called by DashboardCacheService) ──

    /**
     * Compute welcome data for a newcomer user.
     *
     * @return array{first_name: string, city: string|null, preferred_systems: array<int, mixed>, matching_games_count: int, has_location: bool, welcome_message_key: string}
     */
    public function computeWelcomeData(User $user): array
    {
        $firstName = explode(' ', $user->name ?? '')[0];
        $firstName = $firstName !== '' ? $firstName : 'Adventurer';

        // The member's home area is their position (D351): the hub is the
        // city, and the tile — derived from the stored home coordinates —
        // means they have one.
        $city = $user->homeArea()?->cityName();
        $geohash4 = $user->geohash4();
        $hasLocation = $geohash4 !== null;

        // Top 3 preferred game system names
        /** @var list<string> $preferredSystems */
        $preferredSystems = $user->gameSystemPreferences()
            ->take(3)
            ->pluck('game_systems.name')
            ->values()
            ->toArray();

        // Count nearby games matching preferred systems
        $matchingGamesCount = 0;
        if ($geohash4 !== null) {
            $preferredSystemIds = $user->gameSystemPreferences()->pluck('game_systems.id')
                ->filter(fn ($id) => is_string($id))->values()->all();
            $matchingGamesCount = $this->countMatchingNearbyGames($user, $preferredSystemIds, $geohash4);
        }

        // Compute welcome message key based on available data
        $welcomeMessageKey = $this->resolveWelcomeMessageKey($hasLocation, $preferredSystems, $matchingGamesCount);

        Log::debug('dashboard.newcomer_welcome_computed', [
            'user_id' => $user->id,
            'has_location' => $hasLocation,
            'preferred_systems_count' => count($preferredSystems),
            'matching_games_count' => $matchingGamesCount,
            'welcome_message_key' => $welcomeMessageKey,
        ]);

        return [
            'first_name' => $firstName,
            'city' => $city,
            'preferred_systems' => $preferredSystems,
            'matching_games_count' => $matchingGamesCount,
            'has_location' => $hasLocation,
            'welcome_message_key' => $welcomeMessageKey,
        ];
    }

    /**
     * Compute preference-weighted nearby game matches for a newcomer.
     *
     * Scoring:
     *   - Preference match (preferred system): +50
     *   - Proximity (0–30): closer games score higher
     *   - Spots available (0–20): more spots score higher
     *
     * Each game gets relevance_tags for UI badges:
     *   - matches_your_taste: game uses a preferred system
     *   - popular_nearby: participant count ≥ 3
     *   - filling_fast: participant_count >= max_players * 0.7
     *   - starting_soon: within 3 days
     *
     * @return array<string, mixed>
     */
    public function computePreferenceWeightedMatches(User $user, string $geohash4): array
    {
        $preferredSystemIds = $user->gameSystemPreferences()->pluck('game_systems.id')
            ->filter(fn ($id) => is_string($id))->values()->all();
        // Hash set — avoids O(offered × preferred) array_intersect per game.
        $preferredSystemSet = array_fill_keys($preferredSystemIds, true);

        // Exclude games the user already participates in or owns
        $excludeGameIds = $this->getExcludedGameIds($user);

        /** @var Collection<int, Game> $games */
        $games = ProximityQuery::orderByDistance(
            Game::nearbyOpen($geohash4)
                ->whereNotIn('games.id', $excludeGameIds)
                ->visibleTo($user)
                ->with(['gameSystems', 'owner', 'linkedLocation']),
            'locations.latitude',
            'locations.longitude',
            $user->homeCoordinates(),
            'games.id',
        )
            ->limit(30)
            ->get();

        // Score each game
        $home = $user->homeCoordinates();
        $userLat = $home['lat'] ?? null;
        $userLng = $home['lng'] ?? null;

        $scoredGames = $games->map(function ($game) use ($preferredSystemSet, $userLat, $userLng) {
            $rawParticipantCount = $game->getAttributes()['participant_count'] ?? null;
            $participantCount = is_numeric($rawParticipantCount) ? (int) $rawParticipantCount : 0;
            $spotsAvailable = ($game->max_players ?? 0) - $participantCount;

            // Preference match score: +50 if ANY offered system is preferred.
            // Uses the full eager-loaded gameSystems pivot collection (not the
            // single-system bridge accessor) so a multi-system Gathering
            // offering a preferred system receives the bonus.
            $offeredSystemIds = $game->relationLoaded('gameSystems')
                ? $game->gameSystems->pluck('id')->filter(fn ($id) => is_string($id))->values()->all()
                : [];
            $matchesTaste = false;
            foreach ($offeredSystemIds as $systemId) {
                if (isset($preferredSystemSet[$systemId])) {
                    $matchesTaste = true;
                    break;
                }
            }
            $preferenceScore = $matchesTaste ? 50 : 0;

            // Proximity score (0-30)
            $proximityScore = 0;
            $distance = null;
            if ($userLat !== null && $userLng !== null && $game->linkedLocation !== null) {
                $distance = ProximityQuery::haversineDistance(
                    $userLat,
                    $userLng,
                    (float) $game->linkedLocation->latitude,
                    (float) $game->linkedLocation->longitude,
                );
                $proximityScore = max(0, 30 * (1 - min($distance / 40, 1)));
            } else {
                $proximityScore = 15;
            }

            // Spots available score (0-20)
            $spotsScore = min(20, $spotsAvailable * 4);

            $totalScore = $preferenceScore + $proximityScore + $spotsScore;

            // Relevance tags for UI badges
            $relevanceTags = [
                'matches_your_taste' => $matchesTaste,
                'popular_nearby' => $participantCount >= 3,
                // Truthy guard matches the HasCapacity convention (null OR 0 = unlimited)
                // and the sibling DashboardDiscoveryService — an unlimited game can't fill.
                'filling_fast' => $game->max_players > 0 && $participantCount >= ($game->max_players * 0.7),
                'starting_soon' => $game->date_time !== null && now()->diffInDays($game->date_time, false) <= 3,
            ];

            return [
                'score' => $totalScore,
                'distance_km' => $distance !== null ? round($distance, 1) : null,
                'spots_available' => $spotsAvailable,
                'relevance_tags' => $relevanceTags,
                'game' => $game,
            ];
        });

        $topGames = $scoredGames
            ->sortByDesc('score')
            ->take(6)
            ->values();

        $totalNearby = $games->count();
        $preferenceMatchCount = $topGames->filter(
            fn ($item) => $item['relevance_tags']['matches_your_taste'] === true
        )->count();
        $preferenceMatchRate = $topGames->count() > 0
            ? round($preferenceMatchCount / $topGames->count(), 2)
            : 0.0;

        $gameResults = $topGames->map(function ($item) {
            $game = $item['game'];

            return [
                'id' => $game->id,
                'name' => $game->name,
                'date_time' => $game->date_time?->toIso8601String(),
                'expected_duration' => $game->expected_duration,
                'game_system_name' => $game->gameSystems->first()?->name,
                'game_system_id' => $game->gameSystems->first()?->id,
                // Additive: lets the compact newcomer tile render
                // trans_choice('games.content_n_games_on_offer', N) for Gatherings.
                'systems_count' => $game->gameSystems->count(),
                'max_players' => $game->max_players,
                'participant_count' => is_numeric($pc = $game->getAttributes()['participant_count'] ?? null) ? (int) $pc : 0,
                'spots_available' => $item['spots_available'],
                'distance_km' => $item['distance_km'],
                'owner_name' => $game->owner?->name,
                'location_city' => $game->linkedLocation?->city,
                'relevance_tags' => $item['relevance_tags'],
                'score' => $item['score'],
            ];
        })->toArray();

        Log::debug('dashboard.newcomer_matches_computed', [
            'user_id' => $user->id,
            'geohash_4' => $geohash4,
            'total_nearby' => $totalNearby,
            'returned_count' => count($gameResults),
            'preference_match_rate' => $preferenceMatchRate,
        ]);

        return [
            'games' => $gameResults,
            'total_nearby' => $totalNearby,
            'preference_match_rate' => $preferenceMatchRate,
        ];
    }

    /**
     * Compute the 4-step newcomer onboarding progress tracker.
     *
     * Steps:
     *   1. Profile — complete if profile_complete = true
     *   2. Preferences — complete if user has game system preferences
     *   3. Find Game — complete if user has any game participation (even pending)
     *   4. Attend Session — complete if user has attended a completed game
     *
     * @return array<string, mixed>
     */
    public function computeProgressTracker(User $user): array
    {
        $steps = [
            [
                'name' => __('profile.content_profile'),
                'route' => 'profile.edit',
                'is_complete' => false,
            ],
            [
                'name' => __('profile.content_preferences'),
                'route' => 'preferences.index',
                'is_complete' => false,
            ],
            [
                'name' => __('profile.dashboard_newcomer_step_find_game'),
                'route' => 'games.index',
                'is_complete' => false,
            ],
            [
                'name' => __('profile.dashboard_newcomer_step_attend_session'),
                'route' => 'games.index',
                'is_complete' => false,
            ],
        ];

        // Step 1: Profile complete
        if ($user->profile_complete) {
            $steps[0]['is_complete'] = true;
        }

        // Step 2: Has game system preferences
        $hasPreferences = $user->gameSystemPreferences()->exists();
        if ($hasPreferences) {
            $steps[1]['is_complete'] = true;
        }

        // Step 3: Has any game participation (any status including pending)
        $hasParticipation = GameParticipant::whereBelongsTo($user)->exists();
        if ($hasParticipation) {
            $steps[2]['is_complete'] = true;
        }

        // Step 4: Has attended a completed game (as participant, not owner)
        $hasAttended = GameParticipant::whereBelongsTo($user)
            ->where('status', ParticipantStatus::Approved->value)
            ->whereHas('game', fn ($q) => $q
                ->where('status', GameStatus::Completed->value)
                ->where('owner_id', '!=', $user->id)
            )
            ->exists();
        if ($hasAttended) {
            $steps[3]['is_complete'] = true;
        }

        // Compute current step and completion percentage
        $completedCount = count(array_filter($steps, fn ($s) => $s['is_complete']));
        $currentStep = min($completedCount + 1, 4);
        $completionPercentage = (int) round(($completedCount / 4) * 100);

        Log::debug('dashboard.progress_tracker_computed', [
            'user_id' => $user->id,
            'completed_steps' => $completedCount,
            'current_step' => $currentStep,
            'completion_percentage' => $completionPercentage,
        ]);

        return [
            'steps' => $steps,
            'current_step' => $currentStep,
            'completion_percentage' => $completionPercentage,
        ];
    }

    /**
     * Compute nearby compatible people for a newcomer.
     *
     * Queries users in the same geohash tile and its eight neighbours with
     * complete public profiles, excluding self. Sorted by taste compatibility
     * (shared game systems).
     *
     * @return array<string, mixed>
     */
    public function computeNearbyPeople(User $user, string $geohash4): array
    {
        // Viewer's preferred game system IDs
        $viewerSystemIds = to_string_id_array($user->gameSystemPreferences()->pluck('game_systems.id'));
        /** @var array<string> $viewerSystemIds */

        // Query nearby members with public profiles. The box comes from
        // the shared tile math (Geohash::applyNeighbourhood — the tile and
        // its eight neighbours, D361) over the home columns, never inlined
        // here. home_city_id is required: a member whose hub was deleted
        // keeps residual columns but has no home area.
        //
        // The limit keeps the nearest fifty, not an arbitrary cut of nine
        // tiles (ProximityQuery::orderByDistance) — the same nearest-first
        // rule the nearby-games lists follow.
        $nearbyUsers = ProximityQuery::orderByDistance(
            Geohash::applyNeighbourhood(
                User::query()->whereNotNull('home_city_id'),
                $geohash4,
                'users.home_latitude',
                'users.home_longitude',
            )
                ->where('users.id', '!=', $user->id)
                ->where('users.profile_complete', true)
                ->whereNull('users.anonymized_at')
                ->where(function ($q) {
                    $q->where('users.is_disabled', false)
                        ->orWhereNull('users.is_disabled');
                })
                ->select('users.*'),
            'users.home_latitude',
            'users.home_longitude',
            $user->homeCoordinates(),
            'users.id',
        )
            ->limit(50)
            ->get();

        if ($nearbyUsers->isEmpty()) {
            Log::debug('dashboard.newcomer_people_computed', [
                'user_id' => $user->id,
                'geohash_4' => $geohash4,
                'total_nearby' => 0,
                'returned_count' => 0,
            ]);

            return ['people' => [], 'total_nearby' => 0];
        }

        // Bulk-load game system preferences for all candidates
        $candidateIds = to_string_id_array($nearbyUsers->pluck('id'));
        /** @var array<string> $candidateIds */
        $candidateSystemPrefs = $this->bulkLoadGameSystemPreferences($candidateIds);

        // Bulk-load all unique game system names to avoid per-candidate queries
        $allSystemIds = collect($candidateSystemPrefs)->flatten()->unique()->filter()->values()->toArray();
        $systemNames = $allSystemIds !== []
            ? GameSystem::whereIn('id', $allSystemIds)->pluck('name', 'id')->toArray()
            : [];

        // Score by shared game systems
        $scored = $nearbyUsers->map(function ($candidate) use ($viewerSystemIds, $candidateSystemPrefs, $systemNames) {
            $rawSystemIds = $candidateSystemPrefs[$candidate->id] ?? [];
            $candidateSystemIds = is_array($rawSystemIds) ? array_values(array_filter($rawSystemIds, fn (mixed $v) => is_string($v))) : [];
            $sharedSystems = array_intersect($viewerSystemIds, $candidateSystemIds);
            $sharedCount = count($sharedSystems);

            // Resolve the candidate's top system name from the bulk-loaded map
            $topSystemName = null;
            if ($candidateSystemIds !== []) {
                $firstId = $candidateSystemIds[0];
                $topSystemName = $systemNames[$firstId] ?? null;
            }

            return [
                'id' => $candidate->id,
                'name' => $candidate->name,
                'slug' => $candidate->slug,
                'avatar_url' => $candidate->avatar_url,
                'top_system_name' => $topSystemName,
                'reliability_score' => $candidate->reliability_score,
                'shared_systems_count' => $sharedCount,
                'score' => $sharedCount,
            ];
        });

        $topPeople = $scored
            ->sortByDesc('score')
            ->take(6)
            ->values();

        // Remove internal score from output
        $peopleResults = $topPeople->map(fn ($p) => [
            'id' => $p['id'],
            'name' => $p['name'],
            'slug' => $p['slug'],
            'avatar_url' => $p['avatar_url'],
            'top_system_name' => $p['top_system_name'],
            'reliability_score' => $p['reliability_score'],
            'shared_systems_count' => $p['shared_systems_count'],
        ])->toArray();

        Log::debug('dashboard.newcomer_people_computed', [
            'user_id' => $user->id,
            'geohash_4' => $geohash4,
            'total_nearby' => $nearbyUsers->count(),
            'returned_count' => count($peopleResults),
        ]);

        return [
            'people' => $peopleResults,
            'total_nearby' => $nearbyUsers->count(),
        ];
    }

    // ── Private helpers ────────────────────────────────

    /**
     * Count nearby games matching the user's preferred game systems.
     *
     * @param  array<int, string>  $preferredSystemIds
     */
    private function countMatchingNearbyGames(User $user, array $preferredSystemIds, string $geohash4): int
    {
        if ($preferredSystemIds === []) {
            return 0;
        }

        $excludeGameIds = $this->getExcludedGameIds($user);

        // Shared nearby-games scaffold; requireCapacity: false — this is a
        // "how much is happening near you" count, not a join-target list, so
        // full games still count toward the badge.
        return Game::query()
            ->nearbyOpen($geohash4, requireCapacity: false)
            // The cached games.game_system_id anchor was dropped in S06/T06;
            // match via the canonical belongsToMany pivot so a multi-system
            // Gathering offering a preferred system is counted correctly.
            ->whereHas('gameSystems', fn (Builder $q) => $q->whereIn('game_systems.id', $preferredSystemIds))
            ->whereNotIn('games.id', $excludeGameIds)
            ->visibleTo($user)
            ->count();
    }

    /**
     * Get game IDs the user already owns or participates in.
     *
     * @return array<int, mixed>
     */
    private function getExcludedGameIds(User $user): array
    {
        $cacheKey = $user->id;
        if (isset($this->excludedGameIdsCache[$cacheKey])) {
            return $this->excludedGameIdsCache[$cacheKey];
        }

        $ownedGameIds = Game::whereBelongsTo($user, 'owner')->pluck('id');
        $participatingGameIds = GameParticipant::whereBelongsTo($user)
            ->pluck('game_id');

        return $this->excludedGameIdsCache[$cacheKey] = $ownedGameIds->merge($participatingGameIds)->unique()->values()->toArray();
    }

    /**
     * Determine the welcome message key based on available data.
     *
     * Returns one of several keys that map to localized welcome messages.
     *
     * @param  list<string>  $preferredSystems
     */
    private function resolveWelcomeMessageKey(bool $hasLocation, array $preferredSystems, int $matchingGamesCount): string
    {
        if ($hasLocation && $preferredSystems !== [] && $matchingGamesCount > 0) {
            return 'welcome_with_matches';
        }

        if ($hasLocation && $preferredSystems !== []) {
            return 'welcome_no_matches';
        }

        if ($hasLocation) {
            return 'welcome_with_location';
        }

        if ($preferredSystems !== []) {
            return 'welcome_with_preferences';
        }

        return 'welcome_basic';
    }
}
