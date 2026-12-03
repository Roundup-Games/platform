<?php

use App\Services\HomeAreaBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The cut-over: members move onto hubs, and the legacy columns go (D363;
 * M086 / S07-T01).
 *
 * users.location_id was a member's "where I am" — a venues row standing in
 * for a home — and users.phone a contact number that no flow read. A home
 * area is a hub now (2026_11_30_161011) and the contact phone an event
 * carries is the event's own (D364).
 *
 * up() moves every member who had a location onto that location's hub
 * through HomeAreaBackfill — HomeAreaService writes each one — before the
 * column that names the location goes away. The operator's hub rebuild runs
 * afterwards and fills the members' coordinates (HomeAreaService::
 * refreshHubPrecision).
 *
 * down() restores the two columns without their data.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(HomeAreaBackfill::class)->run();

        Schema::table('users', function (Blueprint $table): void {
            $table->dropForeign(['location_id']);
            $table->dropColumn(['location_id', 'phone']);
        });
    }

    public function down(): void
    {
        // The columns come back empty: the cut-over does not run backwards,
        // and the phone numbers and legacy location references that up()
        // dropped are not recovered. Members keep the home areas the
        // cut-over gave them.
        Schema::table('users', function (Blueprint $table): void {
            $table->foreignUuid('location_id')->nullable()->constrained('locations')->nullOnDelete();
            $table->string('phone', 255)->nullable();
        });
    }
};
