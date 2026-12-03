<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Canonical city identity (D359, M086/S02-T01).
 *
 * A city hub is no longer a cluster of typed text plus a geohash region
 * (D171): it is one OpenStreetMap administrative object, resolved once by
 * a reverse lookup and identified by its stable reference. The identity
 * columns are added nullable so every existing registry row survives as
 * a "legacy" row until CityRegistryService claims it (interactive linking)
 * or the one-time cityhubs:rebuild-canonical command adopts it.
 *
 *   osm_type / osm_id / osm_class  the OSM object. osm_type is one letter —
 *                                  N, W or R, the initial of Nominatim's
 *                                  node / way / relation — because that is
 *                                  all the identity needs.
 *   wikidata_id                    the Wikidata Q-id of the same object.
 *   latitude / longitude           the object's centroid, as returned by
 *                                  the geocoder (7 decimals, like locations).
 *   geohash_4                      the centroid's 4-char cell; the first 3
 *                                  characters are region_prefix.
 *
 * The OSM triple is unique among rows that carry an identity: never two
 * rows for one OSM object. It is a PARTIAL unique index — limited to rows
 * where osm_id is not null — because every legacy row holds three NULLs
 * and a plain UNIQUE constraint would admit only one of them. Blueprint
 * cannot compile a predicate, hence the raw DDL (P031).
 *
 * city_cells is the cell-to-city cache: one row per geohash-5 cell that
 * has been resolved. A cell is looked up upstream exactly once; every
 * later location in that cell is linked from the table, with no request
 * (D366: saving a Location never calls the network). The rows follow
 * their city on delete (a merged hub's cells are re-pointed by
 * CityMergeService before the source goes away).
 */
return new class extends Migration
{
    /**
     * The partial unique index on the OSM triple. Named here so the down()
     * path cannot drift from the DDL that created it.
     */
    private const OSM_IDENTITY_INDEX = 'cities_osm_identity_unique';

    public function up(): void
    {
        Schema::table('cities', function (Blueprint $table): void {
            $table->char('osm_type', 1)->nullable();
            $table->unsignedBigInteger('osm_id')->nullable();
            $table->string('osm_class', 64)->nullable();
            $table->string('wikidata_id', 16)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->char('geohash_4', 4)->nullable();

            $table->index('wikidata_id');
        });

        DB::statement(
            'CREATE UNIQUE INDEX '.self::OSM_IDENTITY_INDEX
            .' ON cities (osm_type, osm_id, osm_class) WHERE osm_id IS NOT NULL'
        );

        Schema::create('city_cells', function (Blueprint $table): void {
            $table->char('geohash', 5)->primary();

            $table->foreignUuid('city_id')->constrained('cities')->cascadeOnDelete();

            // Postgres never auto-indexes a foreign key: every read of a
            // city's cells (the merge re-point, the admin view) would be a
            // sequential scan without it (K015).
            $table->index('city_id');

            // A mapping is written once and never edited, so there is no
            // updated_at column (NotificationBatchItem has the same shape).
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('city_cells');

        Schema::table('cities', function (Blueprint $table): void {
            $table->dropIndex(['wikidata_id']);
            $table->dropUnique(self::OSM_IDENTITY_INDEX);

            $table->dropColumn([
                'geohash_4',
                'longitude',
                'latitude',
                'wikidata_id',
                'osm_class',
                'osm_id',
                'osm_type',
            ]);
        });
    }
};
