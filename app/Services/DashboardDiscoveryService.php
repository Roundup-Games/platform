<?php

namespace App\Services;

use App\Enums\CampaignStatus;
use App\Enums\GameStatus;
use App\Enums\ParticipantStatus;
use App\Models\Campaign;
use App\Models\CampaignParticipant;
use App\Models\Game;
use App\Models\GameParticipant;
use App\Models\GMProfile;
use App\Models\Review;
use App\Models\User;
use App\Services\Concerns\DashboardFormatting;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Builds the "Nearby and Noteworthy", "Your Story" (milestone cards),
 * and "Community Pulse" sections for the established-mode dashboard.
 *
 * Unlike the newcomer-mode DiscoveryQueryService, this service does NOT
 * filter by user preference — it shows all nearby scheduled games and
 * computes relevance tags per game to help the user decide.
 */
class DashboardDiscoveryService
{
    use DashboardFormatting;

    /**
     * Get nearby noteworthy games — scheduled games in the next 14 days
     * within the user's geohash tile that they are not already participating in.
     *
     * Unlike newcomer DiscoveryQueryService, this does NOT filter by user
     * preferences. Instead it computes relevance tags per game:
     *   - matches_your_taste: game_system_id in user's preferences
     *   - popular_nearby: participant_count >= 3
     *   - filling_fast: participant_count >= max_players * 0.7
     *   - starting_soon: date_time within 48 hours
     *   - friends_are_going: any social circle participant
     *
     * Returns 3–6 games sorted by relevance tag count (desc), then date_time.
     *
     * Each game: id, name, system_badge, date_time, relative_time,
     * spots_available, distance_km, relevance_tags (array of tag keys).
     *
     * @return array<int, mixed>
     */
    public function getNearbyNoteworthy(User $user, string $geohash4): array
    {
        return $this->computeNearbyNoteworthy($user, $geohash4);
    }

    /**
     * Get milestone identity cards for the user.
     *
     * Computes earned milestone cards:
     *   - veteran_host:      hosted >= 10 completed games
     *   - community_builder: >= 5 unique players across hosted sessions
     *   - campaign_commitment: active in campaign with >= 5 completed sessions
     *   - trusted_voice:     received >= 3 reviews with avg >= 4.5
     *   - explorer:          played >= 5 different game systems
     *
     * Each card: key, title_key (i18n), description_key, icon, earned_at (Carbon|null),
     * is_new (earned within 7 days). Only returns earned cards.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getMilestoneCards(User $user): array
    {
        $cards = app(DashboardCacheService::class)->getMilestoneCards($user);

        // Trust the cache layer: it computes + caches on miss and is failure-isolated
        // (a throwing compute degrades to the section's empty fallback rather than
        // blanking the whole Dashboard). The previous recompute-on-empty here
        // defeated that isolation — it ran the raw computer outside the try/catch on
        // every empty cache read, re-throwing and propagating through the assembler.
        // The milestone cache is invalidated on game events, so freshness is preserved.

        /** @var array<string, array<string, mixed>> $cards */
        return array_values($cards);
    }

    /**
     * Whether to show the Community Pulse section.
     *
     * Returns true if user follows 3+ users and the feed has items.
     */
    public function shouldShowCommunityPulse(User $user): bool
    {
        $followingCount = $user->followings()->count();

        if ($followingCount < 3) {
            return false;
        }

        $feedData = app(DashboardCacheService::class)->getFeedData($user);

        return $feedData['items'] !== [];
    }

    // ── Nearby Noteworthy computation ──────────────────

    /**
     * Compute nearby noteworthy games from scratch.
     *
     * @return array<int, mixed>
     */
    private function computeNearbyNoteworthy(User $user, string $geohash4): array
    {
        // Games the user already owns or participates in
        $ownedGameIds = Game::whereBelongsTo($user, 'owner')->pluck('id');
        $participatingGameIds = GameParticipant::whereBelongsTo($user)
            ->whereIn('status', [
                ParticipantStatus::Approved->value,
                ParticipantStatus::Pending->value,
            ])
            ->pluck('game_id');
        $excludeGameIds = $ownedGameIds->merge($participatingGameIds)->unique()->values()->toArray();

        // User's preferred system IDs for relevance tag — flipped to a hash
        // set so per-game tag checks are isset() instead of O(offered × preferred)
        // array_intersect scans inside the scoring map.
        $preferredSystemIds = $user->gameSystemPreferences()->pluck('game_systems.id')
            ->filter(fn ($id) => is_string($id))->values()->all();
        $preferredSystemSet = array_fill_keys($preferredSystemIds, true);

        // Social circle IDs for friends_are_going tag
        $socialCircleIds = $user->followings()
            ->pluck('related_user_id')
            ->unique()
            ->values()
            ->toArray();

        /** @var Collection<int, Game> $games */
        $games = ProximityQuery::orderByDistance(
            Game::nearbyOpen($geohash4)
                ->whereNotIn('games.id', $excludeGameIds)
                ->visibleTo($user)
                ->with(['gameSystems', 'linkedLocation']),
            'locations.latitude',
            'locations.longitude',
            $user->homeCoordinates(),
            'games.id',
        )
            ->limit(20)
            ->get();

        // Distances are measured from the member's home coordinates
        $home = $user->homeCoordinates();
        $userLat = $home['lat'] ?? null;
        $userLng = $home['lng'] ?? null;

        // Pre-fetch friend participant game IDs to avoid N+1 inside the loop.
        // Stored as a hash set — in_array(..., false) forced a loose linear
        // scan per scored game (O(games × friendGames)).
        $friendGameIds = [];
        $friendGameIdSet = [];
        if ($socialCircleIds !== []) {
            $friendGameIds = GameParticipant::whereIn('game_id', $games->pluck('id'))
                ->where('status', ParticipantStatus::Approved->value)
                ->whereIn('user_id', $socialCircleIds)
                ->pluck('game_id')
                ->filter(fn ($id) => is_string($id))
                ->unique()
                ->values()
                ->all();
            $friendGameIds = array_map(fn (string $id): string => $id, $friendGameIds);
            $friendGameIdSet = array_fill_keys($friendGameIds, true);
        }

        // Compute relevance tags and distance for each game
        $now = now();
        $userLanguage = $user->preferred_language?->value;
        $scoredGames = $games->map(function ($game) use ($preferredSystemSet, $friendGameIdSet, $userLat, $userLng, $now, $userLanguage) {
            $tags = [];
            $rawParticipantCount = $game->getAttributes()['participant_count'] ?? null;
            $participantCount = is_numeric($rawParticipantCount) ? (int) $rawParticipantCount : 0;

            // matches_your_taste — check ALL offered systems (via the pivot
            // collection) so a multi-system Gathering offering a preferred
            // system is tagged correctly, not just the representative first.
            $offeredIds = $game->relationLoaded('gameSystems')
                ? $game->gameSystems->pluck('id')->filter(fn ($id) => is_string($id))->values()->all()
                : [];
            $matchesTaste = false;
            foreach ($offeredIds as $systemId) {
                if (isset($preferredSystemSet[$systemId])) {
                    $matchesTaste = true;
                    break;
                }
            }
            if ($matchesTaste) {
                $tags[] = 'matches_your_taste';
            }

            // matches_your_language
            if ($userLanguage !== null && $game->language === $userLanguage) {
                $tags[] = 'matches_your_language';
            }

            // popular_nearby
            if ($participantCount >= 3) {
                $tags[] = 'popular_nearby';
            }

            // filling_fast
            if ($game->max_players > 0 && $participantCount >= ($game->max_players * 0.7)) {
                $tags[] = 'filling_fast';
            }

            // starting_soon
            if ($game->date_time !== null && $game->date_time->isFuture() && $now->diffInHours($game->date_time) <= 48) {
                $tags[] = 'starting_soon';
            }

            // friends_are_going
            if (isset($friendGameIdSet[$game->id])) {
                $tags[] = 'friends_are_going';
            }

            // Distance
            $distanceKm = null;
            if ($userLat !== null && $userLng !== null && $game->linkedLocation !== null) {
                $distanceKm = ProximityQuery::haversineDistance(
                    $userLat,
                    $userLng,
                    (float) $game->linkedLocation->latitude,
                    (float) $game->linkedLocation->longitude,
                );
            }

            return [
                'id' => $game->id,
                'name' => $game->name,
                'system_badge' => [
                    'name' => $game->gameSystems->first()?->name,
                    'icon' => $game->gameSystems->first()?->coverImageUrl('thumb'),
                    'systems_count' => $game->gameSystems->count(),
                ],
                'date_time' => $game->date_time?->toIso8601String(),
                'relative_time' => $this->formatRelativeTime($game->date_time),
                'spots_available' => $game->max_players !== null
                    ? max(0, $game->max_players - $participantCount)
                    : null,
                'distance_km' => $distanceKm !== null ? round($distanceKm, 1) : null,
                'relevance_tags' => $tags,
                'tag_count' => count($tags),
            ];
        });

        // Sort: more relevance tags first, then by date_time within same tag count
        $sorted = $scoredGames
            ->sortBy(function ($item) {
                $tagCount = $item['tag_count'];
                $dateTime = $item['date_time'] ?? '9999-99-99';

                // Negative tag count for DESC sort, date_time for ASC sort
                return [-$tagCount, $dateTime];
            }, SORT_REGULAR)
            ->take(6)
            ->values();

        // Remove internal tag_count field from output
        return $sorted->map(function ($item) {
            unset($item['tag_count']);

            return $item;
        })->toArray();
    }

    // ── Milestone Cards computation ────────────────────

    /**
     * Compute all milestone cards the user has earned.
     *
     * @return array<int, array<string, mixed>>
     */
    public function computeMilestoneCardsPublic(User $user): array
    {
        return $this->computeMilestoneCards($user);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function computeMilestoneCards(User $user): array
    {
        $cards = [];

        // veteran_host: hosted >= 10 completed games
        $veteranHost = $this->computeVeteranHost($user);
        if ($veteranHost !== null) {
            $cards[] = $veteranHost;
        }

        // community_builder: >= 5 unique players across hosted sessions
        $communityBuilder = $this->computeCommunityBuilder($user);
        if ($communityBuilder !== null) {
            $cards[] = $communityBuilder;
        }

        // campaign_commitment: active in campaign with >= 5 completed sessions
        $campaignCommitment = $this->computeCampaignCommitment($user);
        if ($campaignCommitment !== null) {
            $cards[] = $campaignCommitment;
        }

        // trusted_voice: received >= 3 reviews with avg >= 4.5
        $trustedVoice = $this->computeTrustedVoice($user);
        if ($trustedVoice !== null) {
            $cards[] = $trustedVoice;
        }

        // explorer: played >= 5 different game systems
        $explorer = $this->computeExplorer($user);
        if ($explorer !== null) {
            $cards[] = $explorer;
        }

        return $cards;
    }

    /**
     * veteran_host: hosted >= 10 completed games.
     * earned_at = date of the 10th completed game.
     *
     * @return array<string, mixed>
     */
    private function computeVeteranHost(User $user): ?array
    {
        $completedHostedCount = Game::whereBelongsTo($user, 'owner')
            ->where('status', GameStatus::Completed->value)
            ->count();

        if ($completedHostedCount < 10) {
            return null;
        }

        // Find when the 10th game was completed
        /** @var Game|null $tenthGame */
        $tenthGame = Game::whereBelongsTo($user, 'owner')
            ->where('status', GameStatus::Completed->value)
            ->orderBy('date_time')
            ->skip(9)
            ->first();

        $earnedAt = $tenthGame?->date_time;

        return $this->buildCard(
            'veteran_host',
            'profile.dashboard_story_veteran_host',
            'profile.dashboard_story_veteran_host_desc',
            'trophy',
            $earnedAt,
        );
    }

    /**
     * community_builder: >= 5 unique players across hosted sessions.
     * earned_at = date of the game that brought the 5th unique player.
     *
     * @return array<string, mixed>
     */
    private function computeCommunityBuilder(User $user): ?array
    {
        $hostedGameIds = Game::whereBelongsTo($user, 'owner')
            ->where('status', GameStatus::Completed->value)
            ->pluck('id');

        if ($hostedGameIds->count() === 0) {
            return null;
        }

        $uniquePlayers = GameParticipant::whereIn('game_id', $hostedGameIds)
            ->where('user_id', '!=', $user->id)
            ->where('status', ParticipantStatus::Approved->value)
            ->distinct('user_id')
            ->count('user_id');

        if ($uniquePlayers < 5) {
            return null;
        }

        // Approximate earned_at: date of the most recent completed hosted game
        /** @var Game|null $lastHosted */
        $lastHosted = Game::whereBelongsTo($user, 'owner')
            ->where('status', GameStatus::Completed->value)
            ->orderByDesc('date_time')
            ->first();

        return $this->buildCard(
            'community_builder',
            'profile.dashboard_story_community_builder',
            'profile.dashboard_story_community_builder_desc',
            'groups',
            $lastHosted?->date_time,
        );
    }

    /**
     * campaign_commitment: active in campaign with >= 5 completed sessions.
     * earned_at = when the campaign reached 5 completed sessions.
     *
     * @return array<string, mixed>
     */
    private function computeCampaignCommitment(User $user): ?array
    {
        $campaignIds = CampaignParticipant::whereBelongsTo($user)
            ->where('status', ParticipantStatus::Approved->value)
            ->pluck('campaign_id');

        if ($campaignIds->isEmpty()) {
            return null;
        }

        // Find campaigns the user is in that have >= 5 completed sessions
        // Use whereHas with count check instead of havingRaw (PG grouping issue)
        /** @var Campaign|null $campaign */
        $campaign = Campaign::whereIn('id', $campaignIds)
            ->where('status', CampaignStatus::Active->value)
            ->withCount(['sessions as completed_sessions_count' => function ($query) {
                $query->where('status', GameStatus::Completed->value);
            }])
            ->whereHas('sessions', function ($query) {
                $query->where('status', GameStatus::Completed->value);
            }, '>=', 5)
            ->orderByDesc('completed_sessions_count')
            ->first();

        if ($campaign === null) {
            return null;
        }

        // earned_at: date of the 5th completed session in this campaign
        /** @var Game|null $fifthSession */
        $fifthSession = Game::whereBelongsTo($campaign)
            ->where('status', GameStatus::Completed->value)
            ->orderBy('date_time')
            ->skip(4)
            ->first();

        return $this->buildCard(
            'campaign_commitment',
            'profile.dashboard_story_campaign_commitment',
            'profile.dashboard_story_campaign_commitment_desc',
            'menu_book',
            $fifthSession?->date_time,
        );
    }

    /**
     * trusted_voice: received >= 3 reviews with avg >= 4.5.
     * earned_at = date of the review that satisfied the threshold.
     *
     * @return array<string, mixed>
     */
    private function computeTrustedVoice(User $user): ?array
    {
        // Get user's GM profile
        /** @var GMProfile|null $gmProfile */
        $gmProfile = GMProfile::whereBelongsTo($user)->first();

        if ($gmProfile === null) {
            return null;
        }

        $reviewStats = Review::whereBelongsTo($gmProfile, 'gmProfile')
            ->where('status', 'published')
            ->selectRaw('COUNT(*) as count, AVG(rating) as avg_rating')
            ->first();

        if ($reviewStats === null || $reviewStats->count < 3 || (float) $reviewStats->avg_rating < 4.5) {
            return null;
        }

        // earned_at: date of the 3rd review
        /** @var Review|null $thirdReview */
        $thirdReview = Review::whereBelongsTo($gmProfile, 'gmProfile')
            ->where('status', 'published')
            ->orderBy('created_at')
            ->skip(2)
            ->first();

        return $this->buildCard(
            'trusted_voice',
            'profile.dashboard_story_trusted_voice',
            'profile.dashboard_story_trusted_voice_desc',
            'star',
            $thirdReview?->created_at,
        );
    }

    /**
     * explorer: played >= 5 different game systems (hosted + participated).
     * earned_at = date of the most recent completed game in a unique system.
     *
     * @return array<string, mixed>
     */
    private function computeExplorer(User $user): ?array
    {
        // Count unique game systems across both hosted and participated games
        // via the canonical game_game_system pivot (the cached
        // games.game_system_id anchor was dropped in S06/T06).
        $hostedGameIds = Game::whereBelongsTo($user, 'owner')
            ->where('status', GameStatus::Completed->value)
            ->pluck('id');

        $hostedSystems = $hostedGameIds->isNotEmpty()
            ? DB::table('game_game_system')
                ->whereIn('game_id', $hostedGameIds)
                ->distinct('game_system_id')
                ->pluck('game_system_id')
            : collect();

        $participatedGameIds = GameParticipant::whereBelongsTo($user)
            ->where('status', ParticipantStatus::Approved->value)
            ->pluck('game_id');

        $participatedSystems = $participatedGameIds->isNotEmpty()
            ? DB::table('game_game_system')
                ->whereIn('game_id', $participatedGameIds)
                ->distinct('game_system_id')
                ->pluck('game_system_id')
            : collect();

        $allSystems = $hostedSystems->merge($participatedSystems)->unique();

        if ($allSystems->count() < 5) {
            return null;
        }

        // Approximate earned_at: most recent completed game
        /** @var Game|null $lastGame */
        $lastGame = Game::where(function ($q) use ($user, $participatedGameIds) {
            $q->whereBelongsTo($user, 'owner')
                ->orWhereIn('id', $participatedGameIds);
        })
            ->where('status', GameStatus::Completed->value)
            ->orderByDesc('date_time')
            ->first();

        return $this->buildCard(
            'explorer',
            'profile.dashboard_story_explorer',
            'profile.dashboard_story_explorer_desc',
            'explore',
            $lastGame?->date_time,
        );
    }

    /**
     * Build a milestone card array.
     *
     * @return array<string, mixed>
     */
    private function buildCard(
        string $key,
        string $titleKey,
        string $descriptionKey,
        string $icon,
        ?Carbon $earnedAt,
    ): array {
        $isNew = false;
        if ($earnedAt !== null) {
            $isNew = $earnedAt->gt(now()->subDays(7));
        }

        return [
            'key' => $key,
            'title_key' => $titleKey,
            'description_key' => $descriptionKey,
            'icon' => $icon,
            'earned_at' => $earnedAt?->toIso8601String(),
            'is_new' => $isNew,
        ];
    }
}
