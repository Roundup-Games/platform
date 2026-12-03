<?php

namespace App\Console\Commands;

use App\Jobs\UpdateUserDiscoveryCache;
use App\Models\NearbyDiscoveryView;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Periodic sweep that recomputes discovery caches for users who recently
 * viewed the Nearby tab.
 *
 * Targets only active users (recent nearby_discovery_views) and skips those
 * whose cached geohash_4 still matches the tile of their home area, avoiding
 * redundant cache recomputation for users who haven't moved.
 */
class SweepActiveDiscoveryCaches extends Command
{
    protected $signature = 'discovery:sweep-active
                            {--window=60 : Lookback window in minutes}
                            {--dry-run : List qualifying users without dispatching jobs}';

    protected $description = 'Recompute discovery caches for users who recently viewed the Nearby tab';

    public function handle(): int
    {
        $window = (int) $this->option('window');
        $dryRun = $this->option('dry-run');
        $startedAt = now();

        $this->info("Starting discovery sweep (window: {$window}m".($dryRun ? ', dry-run' : '').')');
        Log::info('discovery.sweep.started', [
            'window_minutes' => $window,
            'dry_run' => $dryRun,
        ]);

        // Build the query: active discovery views joined through users to
        // compare the cached geohash_4 with the member's home tile. A home
        // area is required: a member whose hub was deleted keeps residual
        // columns but has no position.
        $baseQuery = NearbyDiscoveryView::query()
            ->where('last_discovery_view', '>=', now()->subMinutes($window))
            ->whereHas('user', function ($query) {
                $query->where('profile_complete', true)
                    ->whereNotNull('home_city_id');
            });

        // Count total qualifying active users (before geohash filtering)
        $totalActive = (clone $baseQuery)->count();
        $this->info("Found {$totalActive} users with recent discovery views.");

        if ($totalActive === 0) {
            $this->info('No active users to sweep.');

            return self::SUCCESS;
        }

        $dispatchCount = 0;
        $skipCount = 0;
        $failCount = 0;

        // Use chunkById for memory safety on large result sets. The user is
        // eager-loaded per chunk; the home tile is read from the user row, so
        // no further relation is needed.
        (clone $baseQuery)
            ->with('user')
            ->chunkById(100, function ($views) use ($dryRun, &$dispatchCount, &$skipCount, &$failCount) {
                foreach ($views as $view) {
                    /** @var NearbyDiscoveryView $view */
                    $user = $view->user;

                    if ($user === null) {
                        continue;
                    }

                    /** @var User $user */
                    if (! $user->hasHomeArea()) {
                        $skipCount++;

                        continue;
                    }

                    // Optimization: skip if the cached geohash matches the home tile.
                    // Only sweep when the home area has changed (or no prior cache).
                    $cachedGeohash = $view->geohash_4;
                    $currentGeohash = $user->geohash4();

                    // A hub that carries no centroid yet places the member in no
                    // tile: the job would find nothing to compute, so skip it.
                    if ($currentGeohash === null) {
                        $skipCount++;

                        continue;
                    }

                    if ($cachedGeohash !== null && $cachedGeohash !== '' && $cachedGeohash === $currentGeohash) {
                        $skipCount++;

                        continue;
                    }

                    if ($dryRun) {
                        $this->line("  Would dispatch for user {$user->id}".
                            " (cached: {$cachedGeohash}, current: {$currentGeohash})");
                        $dispatchCount++;

                        continue;
                    }

                    try {
                        UpdateUserDiscoveryCache::dispatch($user->id, 'sweep');
                        $dispatchCount++;
                    } catch (\Throwable $e) {
                        $failCount++;
                        Log::error('discovery.sweep.dispatch_failed', [
                            'user_id' => $user->id,
                            'exception' => $e->getMessage(),
                        ]);
                        $this->warn("  Failed to dispatch for user {$user->id}: {$e->getMessage()}");
                    }
                }
            });

        $durationMs = $startedAt->diffInMilliseconds(now());

        $this->newLine();
        $this->info('Sweep complete.');
        $this->info("  Active users: {$totalActive}");
        $this->info('  '.($dryRun ? 'Would dispatch' : 'Dispatched').": {$dispatchCount}");
        $this->info("  Skipped (location unchanged): {$skipCount}");

        if ($failCount > 0) {
            $this->warn("  Dispatch failures: {$failCount}");
        }

        $this->info("  Duration: {$durationMs}ms");

        Log::info('discovery.sweep.completed', [
            'user_count' => $totalActive,
            'job_dispatch_count' => $dispatchCount,
            'skip_count' => $skipCount,
            'fail_count' => $failCount,
            'duration_ms' => $durationMs,
            'dry_run' => $dryRun,
            'window_minutes' => $window,
        ]);

        return self::SUCCESS;
    }
}
