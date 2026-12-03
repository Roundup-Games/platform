<?php

namespace App\Services;

use App\Models\City;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * The cut-over of a member's legacy location onto a hub (D363; M086 / S07-T01).
 *
 * Until M086 a member's "where I am" was users.location_id — a venues row
 * standing in for a home. A home area is a hub now, so every member who had
 * a location moves to that location's hub. HomeAreaService::setHub() writes
 * each one, so the derived columns, the log line and the cache refresh are
 * exactly those of a member who set the area in the UI. This class never
 * writes a home column itself: HomeAreaService stays the only writer of a
 * member's position (D351).
 *
 * A location that was never linked to a hub (locations.city_id is null)
 * places its member nowhere — they end without a home area and the dashboard
 * asks them, as it asks anyone who never set one.
 *
 * The run is idempotent: a member is a candidate only while they have no
 * hub, so a second run moves nobody. It runs once, from the migration that
 * removes users.location_id; once that column is gone, a run is a no-op —
 * the cut-over already happened.
 *
 * Production order: this cut-over runs first, the operator's hub rebuild
 * afterwards. The legacy registry rows carry no centroid yet, so the members
 * placed here get their coordinates when HomeAreaService::refreshHubPrecision
 * — which the rebuild calls — runs. There is no second mechanism here.
 */
class HomeAreaBackfill
{
    /** How many members one round holds; setHub() saves them one by one. */
    private const CHUNK_SIZE = 200;

    public function __construct(private readonly HomeAreaService $homeAreas) {}

    /**
     * Move every member with a legacy location onto that location's hub and
     * return how many moved. A dry run returns the same count and writes
     * nothing: no home column, no log line of the service, no cache refresh.
     */
    public function run(bool $dryRun = false): int
    {
        if (! Schema::hasColumn('users', 'location_id')) {
            return 0;
        }

        if ($dryRun) {
            $count = $this->candidates()->count();

            Log::info('home_area.backfilled', ['count' => $count, 'dry_run' => true]);

            return $count;
        }

        $moved = 0;

        $this->candidates()
            // The key column is qualified on purpose: under the join an
            // unqualified "id" is ambiguous (users and locations both have one).
            ->lazyById(self::CHUNK_SIZE, 'users.id')
            ->each(function (User $member) use (&$moved): void {
                // The hub of the member's legacy location, carried along by
                // the join as hub_id — not a users column, so it is read as
                // an attribute and never written (save() writes dirty columns).
                $city = City::query()->whereKey($member->getAttribute('hub_id'))->first();

                if ($city === null) {
                    return;
                }

                $this->homeAreas->setHub($member, $city, HomeAreaService::SOURCE_IMPORT);

                $moved++;
            });

        Log::info('home_area.backfilled', ['count' => $moved, 'dry_run' => false]);

        return $moved;
    }

    /**
     * Every member who has a legacy location, no hub yet, and whose location
     * belongs to a hub — the row plus the hub the location belongs to.
     *
     * The join is deliberate: the member's location may have been merged
     * into another venue since (a tombstone keeps its hub), and the `unmerged`
     * scope on Location would hide that row from a relation. Reading the
     * table directly puts the member on the hub their location still names.
     *
     * @return Builder<User>
     */
    private function candidates(): Builder
    {
        return User::query()
            ->join('locations', 'locations.id', '=', 'users.location_id')
            ->whereNull('users.home_city_id')
            ->whereNotNull('locations.city_id')
            ->select('users.*', 'locations.city_id as hub_id');
    }
}
