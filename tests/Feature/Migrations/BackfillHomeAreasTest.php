<?php

use App\Enums\HomeAreaPrecision;
use App\Jobs\UpdateUserDiscoveryCache;
use App\Models\City;
use App\Models\Location;
use App\Models\User;
use App\Services\Geohash;
use App\Services\HomeAreaBackfill;
use App\Services\HomeAreaService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\Traits\CapturesLogRecords;

uses(CapturesLogRecords::class);

/*
 * Verifies the cut-over backfill (M086 / S07-T01): every member who had a
 * legacy location (users.location_id, a venues row standing in for a home)
 * moves to that location's hub, written by HomeAreaService exactly as a
 * member's own choice is.
 *
 * The migration that calls the backfill also drops users.location_id, so the
 * column is gone by the time this file runs: each test puts it back inside
 * its own transaction. DDL is transactional in Postgres — the rollback removes
 * the column again — but it is real DDL on the shared database: this
 * directory is bound to the 'ddl-serial' group in tests/Pest.php and must
 * never run under --parallel.
 */

/**
 * The nine home-area columns as the member's row holds them.
 *
 * @return array<string, mixed>
 */
function backfillHomeAreaColumns(User $member): array
{
    return $member->fresh()->only([
        'home_city_id', 'home_precision', 'home_latitude', 'home_longitude',
        'home_geohash_4', 'home_geohash_5', 'home_district', 'home_source', 'home_set_at',
    ]);
}

/**
 * A member as the cut-over finds them: a row pointing at a venue through the
 * legacy column. The column is not on the model any more, so the row is
 * written directly.
 */
function memberWithLegacyLocation(Location $location): User
{
    $member = User::factory()->create();

    DB::table('users')->where('id', $member->id)->update(['location_id' => $location->id]);

    return $member->fresh();
}

beforeEach(function () {
    $this->captureLogRecords();
    Queue::fake();

    if (! Schema::hasColumn('users', 'location_id')) {
        Schema::table('users', function (Blueprint $table): void {
            $table->uuid('location_id')->nullable();
        });
    }
});

it('moves a member with a legacy location onto its hub, written as HomeAreaService writes it', function () {
    $hub = City::factory()->canonical()->create();
    $location = Location::factory()->inCity($hub)->create();
    $member = memberWithLegacyLocation($location);

    expect(app(HomeAreaBackfill::class)->run())->toBe(1);

    $fresh = $member->fresh();

    expect($fresh->home_city_id)->toBe($hub->id)
        ->and($fresh->home_precision)->toBe(HomeAreaPrecision::Hub)
        ->and($fresh->home_source)->toBe(HomeAreaService::SOURCE_IMPORT)
        ->and($fresh->home_set_at)->not->toBeNull()
        ->and($fresh->home_district)->toBeNull()
        // The hub's centroid at the column's seven decimals, and the tiles
        // derived from exactly those stored coordinates.
        ->and($fresh->home_latitude)->toBe(sprintf('%.7F', (float) $hub->latitude))
        ->and($fresh->home_longitude)->toBe(sprintf('%.7F', (float) $hub->longitude))
        ->and($fresh->home_geohash_4)->toBe(Geohash::tilePrefix((float) $fresh->home_latitude, (float) $fresh->home_longitude, 4))
        ->and($fresh->home_geohash_5)->toBe(Geohash::tilePrefix((float) $fresh->home_latitude, (float) $fresh->home_longitude, 5))
        ->and($fresh->homeArea()?->cityName())->toBe($hub->city);

    // Exactly what the service writes: a twin put on the same hub through
    // the service holds the same eight derived columns (only the set time
    // differs, by microseconds).
    $twin = User::factory()->create();
    app(HomeAreaService::class)->setHub($twin, $hub, HomeAreaService::SOURCE_IMPORT);

    expect(backfillHomeAreaColumns($fresh))->toEqual(backfillHomeAreaColumns($twin));

    // The service did the writing: its own line names the member and the
    // source, and the position change reached the cache refresh.
    $set = $this->logRecord('home_area.set');
    expect($set)->not->toBeNull()
        ->and($set['context']['user_id'])->toBe($member->id)
        ->and($set['context']['city_id'])->toBe($hub->id)
        ->and($set['context']['source'])->toBe('import');
    Queue::assertPushed(UpdateUserDiscoveryCache::class, fn (UpdateUserDiscoveryCache $job): bool => $job->userId === $member->id);

    $backfilled = $this->logRecord('home_area.backfilled');
    expect($backfilled)->not->toBeNull()
        ->and($backfilled['context'])->toBe(['count' => 1, 'dry_run' => false]);
});

it('moves every member of a location, and counts them', function () {
    $hub = City::factory()->canonical()->create();
    $location = Location::factory()->inCity($hub)->create();
    $members = collect(range(1, 3))->map(fn (): User => memberWithLegacyLocation($location));

    expect(app(HomeAreaBackfill::class)->run())->toBe(3);

    foreach ($members as $member) {
        expect($member->fresh()->home_city_id)->toBe($hub->id);
    }

    expect($this->logRecord('home_area.backfilled')['context']['count'])->toBe(3);
});

it('is idempotent: a second run moves nobody', function () {
    $hub = City::factory()->canonical()->create();
    $location = Location::factory()->inCity($hub)->create();
    $member = memberWithLegacyLocation($location);

    expect(app(HomeAreaBackfill::class)->run())->toBe(1);

    $setAt = $member->fresh()->home_set_at;

    expect(app(HomeAreaBackfill::class)->run())->toBe(0)
        ->and($member->fresh()->home_set_at)->toEqual($setAt);

    // One write for the member: the second run did not go through the
    // service again.
    expect(array_filter($this->logRecords(), fn (array $record): bool => $record['message'] === 'home_area.set'))->toHaveCount(1);
});

it('counts without moving in a dry run', function () {
    $hub = City::factory()->canonical()->create();
    $location = Location::factory()->inCity($hub)->create();
    $member = memberWithLegacyLocation($location);

    expect(app(HomeAreaBackfill::class)->run(dryRun: true))->toBe(1);

    // Nothing was written: no home column, no line of the service, no job.
    expect(backfillHomeAreaColumns($member))->toBe(array_fill_keys(array_keys(backfillHomeAreaColumns($member)), null))
        ->and($this->logRecord('home_area.set'))->toBeNull();
    Queue::assertNothingPushed();

    $backfilled = $this->logRecord('home_area.backfilled');
    expect($backfilled)->not->toBeNull()
        ->and($backfilled['context'])->toBe(['count' => 1, 'dry_run' => true]);
});

it('leaves a member whose location has no hub alone', function () {
    // A venue never linked to a hub: the member ends without a home area,
    // and the dashboard asks them.
    $location = Location::factory()->create();
    $member = memberWithLegacyLocation($location);

    expect(app(HomeAreaBackfill::class)->run())->toBe(0);

    expect(backfillHomeAreaColumns($member))->toBe(array_fill_keys(array_keys(backfillHomeAreaColumns($member)), null))
        ->and($this->logRecord('home_area.set'))->toBeNull();
    Queue::assertNothingPushed();

    expect($this->logRecord('home_area.backfilled')['context']['count'])->toBe(0);
});

it('keeps the area a member already declared', function () {
    // A member who set an area in the UI before the cut-over keeps it: the
    // legacy location is not theirs any more.
    $legacyHub = City::factory()->canonical()->create();
    $legacyLocation = Location::factory()->inCity($legacyHub)->create();
    $declaredHub = City::factory()->canonical()->create();
    $member = User::factory()->withHomeArea($declaredHub)->create();

    DB::table('users')->where('id', $member->id)->update(['location_id' => $legacyLocation->id]);

    expect(app(HomeAreaBackfill::class)->run())->toBe(0);

    expect($member->fresh()->home_city_id)->toBe($declaredHub->id)
        ->and($this->logRecord('home_area.set'))->toBeNull();
});

it('moves a member whose legacy location was merged into another venue', function () {
    // A tombstone keeps its hub, and the `unmerged` scope on Location would
    // hide it from a relation: the member still goes to the hub their
    // location names.
    $hub = City::factory()->canonical()->create();
    $survivor = Location::factory()->inCity($hub)->create();
    $tombstone = Location::factory()->inCity($hub)->mergedInto($survivor)->create();
    $member = memberWithLegacyLocation($tombstone);

    expect(app(HomeAreaBackfill::class)->run())->toBe(1);

    expect($member->fresh()->home_city_id)->toBe($hub->id)
        ->and($member->fresh()->home_source)->toBe(HomeAreaService::SOURCE_IMPORT);
});

it('is a no-op once the legacy column is gone', function () {
    // The cut-over already happened (the migration ran): nothing to find,
    // nothing to write, nothing to log.
    Schema::table('users', function (Blueprint $table): void {
        $table->dropColumn('location_id');
    });

    expect(app(HomeAreaBackfill::class)->run())->toBe(0);

    expect(Schema::hasColumn('users', 'location_id'))->toBeFalse()
        ->and($this->logRecord('home_area.backfilled'))->toBeNull();
    Queue::assertNothingPushed();
});
