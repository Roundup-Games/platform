<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Index the three foreign keys that reference a venue (K015; M086 review).
 *
 * games.location_id, campaigns.location_id and events.location_id are ON
 * DELETE SET NULL foreign keys that Postgres never indexes on its own.
 * M086 made them lookup paths:
 *
 *  - every Location a model deletes makes Postgres check each of the three
 *    child tables for a referencing row — a sequential scan per table, per
 *    deleted row, and the nightly orphan prune deletes row by row
 *    (PruneOrphanLocations). Measured on a dev database of 521 games: the
 *    check is `Seq Scan on games` without the index and a bitmap index scan
 *    with it;
 *  - the venue search's reuse rule and findVenue() ask which hosts use a
 *    suggested place, and a merge re-points the rows of a merged venue
 *    (LocationMergeService) — both by location_id.
 *
 * A plain CREATE INDEX: the tables are small today (production holds no
 * events at all), and it takes only a SHARE lock, which blocks writes to the
 * table for the milliseconds the build lasts.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const TABLES = ['games', 'campaigns', 'events'];

    public function up(): void
    {
        foreach (self::TABLES as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->index('location_id');
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropIndex(['location_id']);
            });
        }
    }
};
