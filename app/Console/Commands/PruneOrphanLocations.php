<?php

namespace App\Console\Commands;

use App\Console\Concerns\ParsesPositiveIntegerOptions;
use App\Models\Location;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * The orphan prune (D361; M086/S05-T05). Scheduled daily in routes/console.php.
 *
 * A candidate is a location that is neither verified nor a merged tombstone,
 * that is older than the grace period (--hours, 24 by default) and that no
 * game, campaign, event or user references — whatever its source. The grace
 * period protects a place created moments before its game is saved; a
 * verified venue is never a candidate, and a tombstone keeps resolving to its
 * surviving venue (D358).
 *
 * Rows are deleted one by one as models, so the deleting hook runs: a deleted
 * survivor takes its tombstones with it instead of handing them back their
 * visibility.
 */
class PruneOrphanLocations extends Command
{
    use ParsesPositiveIntegerOptions;

    protected $signature = 'locations:prune-orphans
                            {--dry-run : Show what would be deleted without deleting}
                            {--hours=24 : Only delete orphans older than this many hours}';

    protected $description = 'Remove unverified locations that no game, campaign, event or user references';

    public function handle(): int
    {
        // Validate up front: hours=0 removes the just-created safety margin,
        // deleting locations created moments ago that have not yet been
        // linked to a game/event/campaign (a create→link race window).
        if (! $this->positiveIntegerOption('hours', $hours, 'hours')) {
            return self::FAILURE;
        }
        assert($hours !== null); // the --hours signature default (24) guarantees a value
        $dryRun = $this->option('dry-run');
        $cutoff = now()->subHours($hours);

        // The `unmerged` global scope already hides tombstones; the clause is
        // spelled out anyway because this query ends in a delete.
        $orphans = Location::query()
            ->where('is_verified', false)
            ->whereNull('merged_into_id')
            ->where('created_at', '<', $cutoff)
            ->whereDoesntHave('games')
            ->whereDoesntHave('events')
            ->whereDoesntHave('users')
            ->whereDoesntHave('campaigns');

        $count = $orphans->count();
        $deleted = 0;
        $deletedIds = [];

        if ($count === 0) {
            $this->info('No orphan locations found.');
        } elseif ($dryRun) {
            $this->info("[DRY-RUN] Would delete {$count} orphan location(s):");
            $orphans->limit(20)->each(fn (Location $loc) => $this->line(
                "  - {$loc->id} {$loc->name} ({$loc->city}) created {$loc->created_at?->diffForHumans()}"
            ));
            if ($count > 20) {
                $this->line('  ... and '.($count - 20).' more');
            }
        } else {
            $orphans->each(function (Location $loc) use (&$deleted, &$deletedIds): void {
                if ($loc->delete() === true) {
                    $deleted++;
                    $deletedIds[] = to_string_id($loc->getKey());
                }
            });

            $this->info("Deleted {$deleted} orphan location(s).");
        }

        sort($deletedIds);

        // Written once the run is over, so a run that dies halfway leaves no
        // line claiming more than it removed; the scheduler records the failure.
        Log::info('locations.prune', [
            'count' => $count,
            'deleted' => $deleted,
            // Which rows went, so a run can be audited after the fact.
            'deleted_ids' => $deletedIds,
            'dry_run' => $dryRun,
            'hours' => $hours,
        ]);

        return self::SUCCESS;
    }
}
