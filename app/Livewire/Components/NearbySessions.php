<?php

namespace App\Livewire\Components;

use App\Dto\NearbySessionItem;
use App\Dto\ProximityResult;
use App\Enums\Visibility;
use App\Models\Campaign;
use App\Models\Game;
use App\Models\Location;
use App\Services\ProximityQuery;
use App\Traits\HasGuestLocation;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Nearby sessions component with location gate.
 *
 * Flow:
 *   1. Renders the location gate (a device cell or a typed city) only when the
 *      visitor has neither: a member with a home area never sees it (D351).
 *   2. When a location is there (HasGuestLocation::searchOrigin()), queries
 *      ProximityQuery for nearby public game sessions and campaigns within
 *      the configured radius.
 *   3. Results are sorted by BGG rank (nulls last) then date.
 *   4. Renders proximity-sorted cards with distance badges, game system info, and join CTA.
 *   5. When no sessions in primary radius, falls back to wider radius and shows organizer CTA.
 *
 * Dispatches:
 *   location-gate-converted — when location is received and results rendered { source, resultCount }
 */
class NearbySessions extends Component
{
    use HasGuestLocation;

    /** Default search radius in km */
    public float $radius = 10;

    /** Wider fallback radius when primary returns nothing */
    public float $fallbackRadius = 50;

    /** Maximum number of sessions to show */
    public int $limit = 4;

    /** Whether to include campaigns in results */
    public bool $includeCampaigns = true;

    /** Whether we've attempted the wider fallback */
    public bool $triedFallback = false;

    /** Whether results came from the fallback radius */
    public bool $usingFallbackRadius = false;

    /** @var Collection<int, NearbySessionItem>|null Cached session results to avoid re-querying */
    protected ?Collection $cachedSessions = null;

    public function mount(float $radius = 10, int $limit = 4, bool $includeCampaigns = true): void
    {
        $this->radius = $radius;
        $this->limit = $limit;
        $this->includeCampaigns = $includeCampaigns;
    }

    /**
     * When a location is accepted: forget what the previous one found, and
     * log the conversion for analytics.
     *
     * Overrides the trait's hook, not its listener — the listener's single
     * #[On] registration, its cell validation and the MEDIUM-4 rate limit
     * (M053/S1/T07) stay in one place. When throttled the trait never gets
     * here: the last accepted cell is retained and no re-query fires.
     */
    protected function afterGuestLocationUpdated(): void
    {
        // Reset fallback state and cache when a new location arrives
        $this->triedFallback = false;
        $this->usingFallbackRadius = false;
        $this->cachedSessions = null;

        $sessions = $this->getSessions();

        Log::info('Location gate converted', [
            'source' => $this->guestLocationSource ?? 'unknown',
            'result_count' => $sessions->count(),
            'is_fallback' => $this->usingFallbackRadius,
            'radius_km' => $this->usingFallbackRadius ? $this->fallbackRadius : $this->radius,
        ]);
    }

    /**
     * Get nearby sessions, sorted by BGG rank then date.
     *
     * @return Collection<int, NearbySessionItem>
     *
     * @phpstan-impure
     */
    #[Computed]
    public function getSessions(): Collection
    {
        if ($this->cachedSessions !== null) {
            return $this->cachedSessions;
        }

        $origin = $this->searchOrigin();

        if ($origin === null) {
            return collect();
        }

        $proximity = app(ProximityQuery::class);
        $radius = $this->radius;

        // Query games (sessions)
        $gameResults = $proximity->nearby(
            $origin['lat'],
            $origin['lng'],
            $radius,
            'game',
            ['limit' => $this->limit * 2, 'status_filter' => true, 'visibility' => [Visibility::Public->value]],
        );

        // Query campaigns via their sessions if enabled
        $campaignResults = collect();
        if ($this->includeCampaigns) {
            $campaignResults = $this->getNearbyCampaigns($proximity, $radius, $origin);
        }

        // Combine and format. loadCount batches the participant counts into
        // ONE query instead of one COUNT per item below.
        $this->preloadParticipantCounts($gameResults);

        // Eager-load game systems for the batch — the game_system accessor
        // Batch-load gameSystems once for the whole collection — a per-model
        // loadMissing here is still an N+1, just a smaller one.
        $nearbyGames = $gameResults
            ->map(fn (mixed $result) => $result instanceof ProximityResult ? $result->entity : null)
            ->filter(fn (mixed $entity): bool => $entity instanceof Game)
            ->values();

        // Both relations the card reads through LocationDisclosureService
        // (the relationship check) and the chip: loaded here, in two queries
        // for the whole list, never per card.
        EloquentCollection::make($nearbyGames)->loadMissing(['gameSystems', 'owner']);

        $all = $gameResults->map(function (mixed $result) {
            if (! $result instanceof ProximityResult) {
                return null;
            }
            $game = $result->entity;
            if (! $game instanceof Game) {
                return null;
            }

            return new NearbySessionItem(
                entity: $game,
                location: $result->location,
                distance_km: $result->distanceKm,
                game_system: $game->gameSystem,
                participant_count: $game->participants_count ?? $game->participants()->count(),
                type: 'session',
            );
        })->merge($campaignResults);

        $all = $all->filter(fn (mixed $item) => $item instanceof NearbySessionItem);

        // Sort by BGG rank (nulls last), then by distance
        $sorted = $all->sortBy(function (NearbySessionItem $item) {
            $rank = $item->game_system?->bgg_rank;

            return [$rank === null ? PHP_INT_MAX : $rank, $item->distance_km];
        })->values();

        // If primary radius returns nothing, try fallback
        if ($sorted->isEmpty() && ! $this->triedFallback) {
            $this->triedFallback = true;
            $this->usingFallbackRadius = true;

            // Re-query with fallback radius
            $fallbackResults = $proximity->nearby(
                $origin['lat'],
                $origin['lng'],
                $this->fallbackRadius,
                'game',
                ['limit' => $this->limit, 'status_filter' => true, 'visibility' => [Visibility::Public->value]],
            );

            $this->preloadParticipantCounts($fallbackResults);
            EloquentCollection::make(
                $fallbackResults
                    ->map(fn (mixed $result): mixed => $result instanceof ProximityResult ? $result->entity : null)
                    ->filter(fn (mixed $entity): bool => $entity instanceof Game)
                    ->values(),
            )->loadMissing(['gameSystems', 'owner']);

            $sorted = $fallbackResults->map(function (mixed $result) {
                if (! $result instanceof ProximityResult) {
                    return null;
                }
                $game = $result->entity;
                if (! $game instanceof Game) {
                    return null;
                }

                return new NearbySessionItem(
                    entity: $game,
                    location: $result->location,
                    distance_km: $result->distanceKm,
                    game_system: $game->gameSystem,
                    participant_count: $game->participants_count ?? $game->participants()->count(),
                    type: 'session',
                );
            })->filter(fn (mixed $item) => $item instanceof NearbySessionItem)->sortBy(function (NearbySessionItem $item) {
                $rank = $item->game_system?->bgg_rank;

                return [$rank === null ? PHP_INT_MAX : $rank, $item->distance_km];
            })->values();
        }

        $this->cachedSessions = $sorted->take($this->limit);

        return $this->cachedSessions;
    }

    /**
     * Whether there are no sessions in any radius.
     */
    #[Computed]
    public function getIsEmpty(): bool
    {
        return $this->searchOrigin() !== null && $this->getSessions()->isEmpty();
    }

    /**
     * Format distance for display.
     */
    public function formatDistance(float $km): string
    {
        if ($km < 1) {
            return __('discovery.content_meters_m_away', ['meters' => round($km * 1000)]);
        }

        return __('discovery.content_km_km_away', ['km' => number_format($km, 1)]);
    }

    /**
     * Get nearby campaigns through their scheduled sessions' locations.
     *
     * @param  array{lat: float, lng: float, source: string}  $origin
     * @param  array{lat: float, lng: float, source: string}  $origin  where the visitor stands (searchOrigin())
     * @return Collection<int, NearbySessionItem>
     */
    protected function getNearbyCampaigns(ProximityQuery $proximity, float $radius, array $origin): Collection
    {
        // Get public scheduled games that belong to campaigns within radius
        $gameResults = $proximity->nearby(
            $origin['lat'],
            $origin['lng'],
            $radius,
            'game',
            ['limit' => 50, 'status_filter' => true, 'visibility' => [Visibility::Public->value]],
        );

        // Each campaign's nearest session (deduplicated). Delegated to
        // ProximityQuery::nearestSessionByCampaign() — the single tested source of
        // truth shared with DiscoveryQueryService. The former inline copy misused
        // sortBy() as a 2-arg comparator and picked an arbitrary — not nearest —
        // session, surfacing a wrong distance per campaign.
        $nearestByCampaign = $proximity->nearestSessionByCampaign($gameResults);

        if ($nearestByCampaign->isEmpty()) {
            return collect();
        }

        // Load campaigns and map with distance
        $campaigns = Campaign::whereIn('id', $nearestByCampaign->keys())
            ->where('visibility', 'public')
            ->where('status', '!=', 'completed')
            ->get();

        // Both in one go: the participant counts, and the game systems the
        // card lists — without the eager load, the first card's gameSystem
        // accessor would lazy-load, and lazy loading is disabled.
        $campaigns->loadCount('participants')->loadMissing(['gameSystems', 'owner']);

        return $campaigns->map(function ($campaign) use ($nearestByCampaign) {
            $gameResult = $nearestByCampaign->get($campaign->id);
            $loc = $gameResult instanceof ProximityResult ? $gameResult->location : null;
            $dist = $gameResult instanceof ProximityResult ? $gameResult->distanceKm : 0;

            return new NearbySessionItem(
                entity: $campaign,
                location: $loc,
                distance_km: $dist,
                game_system: $campaign->gameSystem,
                participant_count: $campaign->participants_count ?? $campaign->participants()->count(),
                type: 'campaign',
            );
        });
    }

    /**
     * Batch participant counts for a page of proximity results in ONE query
     * instead of one COUNT per item. map()/filter() degrade to base
     * Collections (no loadCount), so the filtered entities are re-wrapped
     * in an Eloquent Collection; loadCount mutates the shared models, which
     * the later ->map() over the original results then reads.
     *
     * @param  Collection<int, mixed>  $results
     */
    private function preloadParticipantCounts(Collection $results): void
    {
        (new EloquentCollection(
            $results
                ->map(fn (mixed $result) => $result instanceof ProximityResult ? $result->entity : null)
                ->filter(fn (mixed $entity) => $entity instanceof Game)
                ->values()
                ->all(),
        ))->loadCount('participants');
    }

    public function render(): View
    {
        return view('livewire.components.nearby-sessions');
    }
}
