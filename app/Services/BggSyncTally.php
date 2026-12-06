<?php

namespace App\Services;

use App\Dto\SyncWork;

/**
 * Counter of what the BGG sync did while upserting one item, including the
 * upserts that item triggers (an expansion's auto-fetched base game).
 *
 * One instance per item: the sync merges it into its SyncWork only when the
 * item succeeded, so a failed item reports no work. Mutable by design; never
 * exposed outside the service.
 */
final class BggSyncTally
{
    public int $created = 0;

    public int $contentChanged = 0;

    public int $statisticsChanged = 0;

    public int $unchanged = 0;

    public int $coversDownloaded = 0;

    public int $coversKept = 0;

    public function snapshot(): SyncWork
    {
        return new SyncWork(
            created: $this->created,
            contentChanged: $this->contentChanged,
            statisticsChanged: $this->statisticsChanged,
            unchanged: $this->unchanged,
            coversDownloaded: $this->coversDownloaded,
            coversKept: $this->coversKept,
        );
    }
}
