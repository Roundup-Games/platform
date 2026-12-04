<?php

use App\Models\City;
use App\Models\Location;
use App\Models\User;
use App\Services\HomeAreaBackfill;
use App\Services\HomeAreaService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\Traits\CapturesLogRecords;

uses(CapturesLogRecords::class);

/*
 * Executes the cut-over migration itself (M086 / S07-T01) against the legacy
 * shape it was written for. BackfillHomeAreasTest proves HomeAreaBackfill::run()
 * on a column the test adds by hand; this file pins what only the migration's
 * up() does — the backfill first, then the legacy foreign key and the two
 * columns gone — on populated rows, because that order is what makes the
 * production cut-over lossless (R123). down() runs too: the columns come back
 * empty, as its docblock says.
 *
 * Real DDL inside the test's transaction (DDL is transactional in Postgres, so
 * the rollback removes what the test built): this directory is the 'ddl-serial'
 * group in tests/Pest.php and never runs under --parallel.
 */

/**
 * Put the legacy columns back as the baseline held them: users.location_id
 * with its conventional foreign key, and users.phone.
 */
function restoreLegacyMemberColumns(): void
{
    Schema::table('users', function (Blueprint $table): void {
        $table->uuid('location_id')->nullable();
        $table->string('phone', 255)->nullable();
    });

    DB::statement('ALTER TABLE users ADD CONSTRAINT users_location_id_foreign FOREIGN KEY (location_id) REFERENCES locations(id) ON DELETE SET NULL');
}

/**
 * A member as the cut-over finds them: a row pointing at a venue through the
 * legacy column, with a phone on record. The columns are not on the model any
 * more, so the row is written directly.
 */
function cutOverMemberWithLegacyLocation(?Location $location, ?string $phone = null): User
{
    $member = User::factory()->create();

    DB::table('users')->where('id', $member->id)->update([
        'location_id' => $location?->id,
        'phone' => $phone,
    ]);

    return $member->fresh();
}

it('moves every member with a legacy location onto its hub before the legacy columns go, and is a no-op afterwards', function () {
    $this->captureLogRecords();
    Queue::fake();
    restoreLegacyMemberColumns();

    $hub = City::factory()->canonical()->create();
    $placed = Location::factory()->inCity($hub)->create();
    $unplaced = Location::factory()->create();
    $member = cutOverMemberWithLegacyLocation($placed, '+49301234567');
    $memberWithoutHub = cutOverMemberWithLegacyLocation($unplaced, '030 1234567');
    $memberWithoutLocation = cutOverMemberWithLegacyLocation(null);

    $migration = require database_path('migrations/2026_12_01_163656_remove_legacy_member_location_and_phone_from_users.php');

    $migration->up();

    // Both columns are gone — with the stored phone numbers — and the one
    // member whose location belonged to a hub is on it, written as an import.
    expect(Schema::hasColumn('users', 'location_id'))->toBeFalse()
        ->and(Schema::hasColumn('users', 'phone'))->toBeFalse()
        ->and($member->fresh()->home_city_id)->toBe($hub->id)
        ->and($member->fresh()->home_source)->toBe(HomeAreaService::SOURCE_IMPORT)
        ->and($member->fresh()->home_precision->value)->toBe('hub')
        // A location without a hub places its member nowhere; no location, no area.
        ->and($memberWithoutHub->fresh()->hasHomeArea())->toBeFalse()
        ->and($memberWithoutLocation->fresh()->hasHomeArea())->toBeFalse()
        ->and($this->logRecord('home_area.backfilled')['context'])->toBe(['count' => 1, 'dry_run' => false]);

    // The column the candidates need is gone: a second run moves nobody and
    // cannot fail.
    expect(app(HomeAreaBackfill::class)->run())->toBe(0);

    // down(): the columns return, and the cut-over does not run backwards —
    // the phone numbers and the legacy references stay gone.
    $migration->down();

    expect(Schema::hasColumn('users', 'location_id'))->toBeTrue()
        ->and(Schema::hasColumn('users', 'phone'))->toBeTrue()
        ->and(DB::table('users')->whereNotNull('phone')->count())->toBe(0)
        ->and(DB::table('users')->whereNotNull('location_id')->count())->toBe(0)
        ->and($member->fresh()->home_city_id)->toBe($hub->id);
});
