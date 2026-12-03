<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A member's home area on the member (D351, D352; M086 / S03-T01).
 *
 * A home area is a city-hub reference plus, optionally, one coarse
 * geohash-5 cell. It lives on users and never as a `locations` row: that
 * table is reserved for real places that host games. HomeAreaService is
 * the only writer of these columns.
 *
 *   home_city_id      the hub: a cities row. Null when a hub is deleted
 *                     (SET NULL — a member is never deleted with a hub).
 *   home_precision    'hub' or 'neighborhood' (App\Enums\HomeAreaPrecision).
 *   home_latitude /   at hub precision the city centroid, at neighborhood
 *   home_longitude    precision the centre of the cell — never a device
 *                     fix. Null while the hub carries no centroid.
 *   home_geohash_4 /  the tiles the coordinates lie in: the key of every
 *   home_geohash_5    tile query on members, derived — never typed.
 *   home_district     the district Nominatim returns for the cell centre
 *                     (neighborhood precision only), or null on a miss.
 *   home_source       browser, declared or import (HomeAreaService).
 *   home_set_at       when the member (or the cut-over) last set it.
 *
 * Postgres never auto-indexes a foreign key: home_city_id carries its own
 * index (K015), as the hub's member count and the merge re-point read it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->foreignUuid('home_city_id')->nullable()->constrained('cities')->nullOnDelete();
            $table->string('home_precision', 12)->nullable();
            $table->decimal('home_latitude', 10, 7)->nullable();
            $table->decimal('home_longitude', 10, 7)->nullable();
            $table->char('home_geohash_4', 4)->nullable();
            $table->char('home_geohash_5', 5)->nullable();
            $table->string('home_district', 64)->nullable();
            $table->string('home_source', 20)->nullable();
            $table->timestamp('home_set_at')->nullable();

            $table->index('home_geohash_4');
            $table->index('home_city_id');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropForeign(['home_city_id']);
            $table->dropIndex(['home_city_id']);
            $table->dropIndex(['home_geohash_4']);

            $table->dropColumn([
                'home_set_at',
                'home_source',
                'home_district',
                'home_geohash_5',
                'home_geohash_4',
                'home_longitude',
                'home_latitude',
                'home_precision',
                'home_city_id',
            ]);
        });
    }
};
