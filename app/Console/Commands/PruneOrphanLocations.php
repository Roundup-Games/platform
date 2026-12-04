<?php

namespace App\Console\Commands;

use App\Console\Concerns\ParsesPositiveIntegerOptions;
use App\Models\Location;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * The orphan prune (D361; M086/S05-T05). Scheduled daily in routes/console.php.
 *
 * A candidate is a location that is neither verified, a merged tombstone
 * nor managed, that is older than the grace period (--hours, 24 by
 * default) and that no game, campaign or event references — whatever its
 * source. The grace period protects a place created moments before its
 * game is saved; a verified venue is never a candidate, a tombstone keeps
 * resolving to its surviving venue (D358), and a managed venue keeps its
 * public page: an approved claim hands a venue to a manager without
 * verifying it (VenueClaimService::approveClaim), and that manager is what
 * makes its page public (Location::scopePublicVenuePage) — its reviews hang
 * off it, and its URL is in the sitemap. Such a row is a place somebody is
 * responsible for, not an orphan; deleting it would 404 a public URL and
 * orphan the reviews (the morph has no cascade). Whether the lifecycle
 * calls it `suggested` is D358's open wording question; the prune does not
 * wait for it.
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

    protected $description = 'Remove unverified, unmanaged locations that no game, campaign or event references';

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
        // spelled out anyway because this query ends in a delete. A managed
        // venue is a public place with a manager (the claim path), never an
        // orphan — verified and managed are the two states that give a venue
        // a public page, and only the first was exempt until now.
        $orphans = Location::query()
            ->where('is_verified', false)
            ->whereNull('merged_into_id')
            ->whereNull('managed_by')
            ->where('created_at', '<', $cutoff)
            ->whereDoesntHave('games')
            ->whereDoesntHave('events')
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
