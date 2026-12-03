<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Venue identity and tombstone merges (D357, D358; M086 / S05-T01).
 *
 * A venue is identified by its OpenStreetMap object, not by Nominatim's
 * place_id (which the service documents as not persistent):
 *
 *   osm_type / osm_id / osm_class  the OSM object. osm_type is one letter —
 *                                  N, W or R, the initial of Nominatim's
 *                                  node / way / relation.
 *   wikidata_id                    the Wikidata Q-id of the same object; a
 *                                  secondary key for cross-walking merges.
 *
 * The columns are added nullable so every existing row survives as a
 * legacy row (identified by place_id only) until VenueIntakeService claims
 * it. The OSM triple is unique among LIVE rows that carry an identity. It
 * is a PARTIAL unique index — limited to rows where osm_id is not null AND
 * merged_into_id is null — for two reasons: every legacy row holds NULLs,
 * and a merged tombstone keeps its copy of the identity for the audit trail
 * while the survivor may take the same identity over. Blueprint cannot
 * compile a predicate, hence the raw DDL (P031).
 *
 * Merges no longer delete the duplicate (D358). The source becomes a
 * tombstone: merged_into_id points at the surviving venue, its old id and
 * slug keep resolving, and the `unmerged` global scope on Location keeps it
 * out of every listing.
 *
 *   merged_into_id  the survivor. Null when the survivor is deleted (SET
 *                   NULL — a tombstone never deletes a venue with it).
 *
 * Postgres never auto-indexes a foreign key: merged_into_id carries its own
 * index (K015), as the redirect, the admin lifecycle view and the intake's
 * chain walk all read by it.
 */
return new class extends Migration
{
    /**
     * The partial unique index on the OSM triple. Named here so the down()
     * path cannot drift from the DDL that created it.
     */
    private const OSM_IDENTITY_INDEX = 'locations_osm_identity_unique';

    public function up(): void
    {
        Schema::table('locations', function (Blueprint $table): void {
            $table->char('osm_type', 1)->nullable();
            $table->unsignedBigInteger('osm_id')->nullable();
            $table->string('osm_class', 64)->nullable();
            $table->string('wikidata_id', 16)->nullable();
            $table->uuid('merged_into_id')->nullable();

            $table->foreign('merged_into_id')->references('id')->on('locations')->nullOnDelete();
            $table->index('merged_into_id');
        });

        DB::statement(
            'CREATE UNIQUE INDEX '.self::OSM_IDENTITY_INDEX
            .' ON locations (osm_type, osm_id, osm_class)'
            .' WHERE osm_id IS NOT NULL AND merged_into_id IS NULL'
        );
    }

    public function down(): void
    {
        Schema::table('locations', function (Blueprint $table): void {
            $table->dropForeign(['merged_into_id']);
            $table->dropIndex(['merged_into_id']);
            $table->dropUnique(self::OSM_IDENTITY_INDEX);

            $table->dropColumn([
                'merged_into_id',
                'wikidata_id',
                'osm_class',
                'osm_id',
                'osm_type',
            ]);
        });
    }
};
