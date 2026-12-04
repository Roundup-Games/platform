<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The member count of a city hub (M086 / S03-T05).
 *
 * members_count is the number of non-anonymised members whose home area is
 * this city (users.home_city_id): the people based there, counted as they
 * are — never floored, never estimated (R067).
 *
 * It is a snapshot between recomputes. The scheduled cityhubs:recompute
 * command writes it, the cities table in the admin panel shows it, and the
 * area screen's ranked hub list orders by it (HomeAreaHint) — a rank may
 * lag a member's move by one recompute, which a rank tolerates. The public
 * hub page does not read it: it reads the count inside
 * CityDirectoryService's cached resolution, which HomeAreaService forgets
 * on every change of a member's hub, so the page stays fresh between two
 * recomputes.
 *
 * Nullable, with no default: null means the recompute has not written the
 * row yet. A city without members is written as 0 — a real count — so the
 * two can never be confused.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cities', function (Blueprint $table): void {
            $table->integer('members_count')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('cities', function (Blueprint $table): void {
            $table->dropColumn('members_count');
        });
    }
};
