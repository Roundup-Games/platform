<?php

namespace App\Services;

use App\Models\Location;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Merges a duplicate venue into its survivor (D358; M086/S05-T01).
 *
 * The source is not deleted any more: it becomes a tombstone. Every
 * reference is re-pointed to the target, then merged_into_id is set on the
 * source row, which
 *   - keeps the old id resolvable (VenueIntakeService follows the pointer),
 *   - keeps the old slug resolvable (VenueDetail redirects to the survivor),
 *   - and hides the row from every listing through Location's `unmerged`
 *     global scope, so a tombstone never appears in a picker, the directory,
 *     the sitemap or Filament by accident.
 *
 * References move as one transaction; the tombstone write is the last step,
 * so a failure anywhere leaves the duplicate exactly as it was.
 */
class LocationMergeService
{
    /**
     * Merge source location into target location.
     *
     * In a DB transaction:
     * 1. Reassign all FK references from source to target via raw UPDATE.
     * 2. Count affected rows per table.
     * 3. Turn the source into a tombstone (merged_into_id) instead of deleting it.
     * 4. Return counts per table.
     *
     * The users step stays until users.location_id is removed (M086/S07).
     *
     * @param  Location  $source  The location to merge away (becomes a tombstone).
     * @param  Location  $target  The location to merge into (kept).
     * @return array{games: int, events: int, campaigns: int, users: int, source_id: string, target_id: string}
     *
     * @throws \Throwable
     */
    public function merge(Location $source, Location $target, ?User $actedBy = null): array
    {
        if ($source->is($target)) {
            throw new \InvalidArgumentException('Cannot merge a location into itself.');
        }

        // A tombstone already resolves somewhere; re-pointing it would rewrite
        // history. And the survivor must be a live venue — merging into a
        // tombstone would chain a redirect onto a redirect.
        if ($source->isMerged()) {
            throw new \InvalidArgumentException('Cannot merge a location that is already merged.');
        }

        if ($target->isMerged()) {
            throw new \InvalidArgumentException('Cannot merge a location into a merged location.');
        }

        $sourceId = $source->id;
        $targetId = $target->id;

        $now = now();

        $counts = DB::transaction(function () use ($sourceId, $targetId, $source, $now) {
            $games = DB::table('games')
                ->where('location_id', $sourceId)
                ->update(['location_id' => $targetId, 'updated_at' => $now]);

            $events = DB::table('events')
                ->where('location_id', $sourceId)
                ->update(['location_id' => $targetId, 'updated_at' => $now]);

            $campaigns = DB::table('campaigns')
                ->where('location_id', $sourceId)
                ->update(['location_id' => $targetId, 'updated_at' => $now]);

            $users = DB::table('users')
                ->where('location_id', $sourceId)
                ->update(['location_id' => $targetId, 'updated_at' => $now]);

            // The tombstone write. save() (not a mass update) so the model
            // events fire: Location's saving hook sees isMerged() and leaves
            // the slug alone, and the observers treat the row like any other
            // venue write.
            $source->merged_into_id = $targetId;
            $source->save();

            return [
                'games' => $games,
                'events' => $events,
                'campaigns' => $campaigns,
                'users' => $users,
            ];
        });

        Log::info('Location merge completed', [
            'source_id' => $sourceId,
            'target_id' => $targetId,
            'counts' => $counts,
            'merged_by' => $actedBy->id ?? auth()->id(),
        ]);

        return [
            'source_id' => $sourceId,
            'target_id' => $targetId,
            ...$counts,
        ];
    }
}
