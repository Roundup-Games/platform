<?php

use App\Models\Campaign;
use App\Models\City;
use App\Models\Game;
use App\Models\GameSystem;
use App\Models\Location;
use App\Models\User;
use App\Support\Scheduling\ScheduleInventory;
use App\Support\Scheduling\TaskIdentity;
use Illuminate\Console\Scheduling\Event;
use Tests\Traits\CapturesLogRecords;

uses(CapturesLogRecords::class);

it('deletes orphan locations with zero references and keeps the referenced and the recent ones', function () {
    // An orphan (no games, events or campaigns referencing it)
    Location::factory()->create([
        'source' => 'manual',
        'name' => 'Orphan Location',
        'city' => 'Nowhere',
        'created_at' => now()->subDays(2),
    ]);

    // A referenced location (should NOT be deleted)
    $referenced = Location::factory()->create([
        'source' => 'manual',
        'name' => 'Referenced Location',
        'city' => 'Somewhere',
        'created_at' => now()->subDays(2),
    ]);
    Game::factory()->create(['location_id' => $referenced->id]);

    // A recent orphan (should NOT be deleted — too recent)
    Location::factory()->create([
        'source' => 'manual',
        'name' => 'Recent Orphan',
        'city' => 'Recent',
        'created_at' => now()->subHours(1),
    ]);

    $this->artisan('locations:prune-orphans')
        ->expectsOutput('Deleted 1 orphan location(s).')
        ->assertSuccessful();

    expect(Location::where('name', 'Orphan Location')->exists())->toBeFalse()
        ->and(Location::where('name', 'Referenced Location')->exists())->toBeTrue()
        ->and(Location::where('name', 'Recent Orphan')->exists())->toBeTrue();
});

it('does not count a member of a location hub as a reference', function () {
    // A member's home area is the hub, never one of its venues (D351; the
    // users check went with users.location_id, S07-T01): a member on the
    // hub keeps none of its venues from the prune.
    $hub = City::factory()->canonical()->create();
    Location::factory()->inCity($hub)->create([
        'source' => 'manual',
        'is_verified' => false,
        'name' => 'Unreferenced Hub Venue',
        'created_at' => now()->subDays(2),
    ]);
    User::factory()->withHomeArea($hub)->create();

    $this->artisan('locations:prune-orphans')
        ->expectsOutput('Deleted 1 orphan location(s).')
        ->assertSuccessful();

    expect(Location::where('name', 'Unreferenced Hub Venue')->exists())->toBeFalse()
        ->and(User::query()->whereBelongsTo($hub, 'homeCity')->count())->toBe(1);
});

it('prunes an unverified orphan whatever its source', function (string $source) {
    // Only `manual` used to be covered; the intake's rows and every legacy
    // source are pruned on the same terms. `admin` is listed on purpose: a
    // back-office row created unticked (M086/S10-T03) gets no exemption.
    Location::factory()->create([
        'source' => $source,
        'is_verified' => false,
        'name' => 'Orphan Place',
        'city' => 'Nowhere',
        'created_at' => now()->subDays(2),
    ]);

    $this->artisan('locations:prune-orphans')
        ->expectsOutput('Deleted 1 orphan location(s).')
        ->assertSuccessful();

    expect(Location::where('name', 'Orphan Place')->exists())->toBeFalse();
})->with(['manual', 'venue', 'geocode', 'google', 'admin']);

it('keeps a verified orphan', function () {
    Location::factory()->verifiedVenue()->create([
        'name' => 'Verified Without Sessions',
        'city' => 'Somewhere',
        'created_at' => now()->subDays(2),
    ]);

    $this->artisan('locations:prune-orphans')
        ->expectsOutput('No orphan locations found.')
        ->assertSuccessful();

    expect(Location::where('name', 'Verified Without Sessions')->exists())->toBeTrue();
});

it('keeps a merged tombstone', function () {
    // A tombstone that kept neither its verification nor any reference: a
    // candidate on every other count, exempt because its id keeps resolving.
    $survivor = Location::factory()->verifiedVenue()->create([
        'name' => 'Surviving Venue',
        'city' => 'Somewhere',
        'created_at' => now()->subDays(2),
    ]);
    $tombstone = Location::factory()->create([
        'source' => 'venue',
        'is_verified' => false,
        'name' => 'Merged Away',
        'city' => 'Nowhere',
        'created_at' => now()->subDays(2),
        'merged_into_id' => $survivor->id,
    ]);

    $this->artisan('locations:prune-orphans')
        ->expectsOutput('No orphan locations found.')
        ->assertSuccessful();

    expect(Location::withoutGlobalScope('unmerged')->whereKey($tombstone->id)->exists())->toBeTrue();
});

it('keeps a managed venue that is not verified and that nothing references', function () {
    // An approved claim hands a venue to a manager without verifying it, and
    // the manager is what keeps its public page up (Location::scopePublicVenuePage
    // reads is_verified or managed_by). To the prune it looked like any other
    // unverified, unreferenced row: a nightly run took the public URL and the
    // venue's reviews (a morph with no cascade) with it.
    $venue = Location::factory()->managedBy(User::factory()->create())->create([
        'name' => 'Claimed Venue Without Sessions',
        'city' => 'Somewhere',
        'created_at' => now()->subDays(2),
    ]);

    // The same row without a manager is the orphan the prune exists for, in
    // the same run: the manager is the only difference between the two.
    Location::factory()->create([
        'source' => 'venue',
        'is_verified' => false,
        'name' => 'Unmanaged Orphan',
        'city' => 'Nowhere',
        'created_at' => now()->subDays(2),
    ]);

    $this->artisan('locations:prune-orphans')
        ->expectsOutput('Deleted 1 orphan location(s).')
        ->assertSuccessful();

    expect(Location::where('name', 'Unmanaged Orphan')->exists())->toBeFalse()
        ->and(Location::whereKey($venue->id)->exists())->toBeTrue()
        ->and(Location::publicVenuePage()->whereKey($venue->id)->exists())->toBeTrue();
});

it('lists a managed venue in no dry run', function () {
    // The operator glances at this list before the production prune runs; a
    // public venue must not be on it.
    Location::factory()->managedBy(User::factory()->create())->create([
        'name' => 'Claimed Venue Without Sessions',
        'city' => 'Somewhere',
        'created_at' => now()->subDays(2),
    ]);

    $this->artisan('locations:prune-orphans', ['--dry-run' => true])
        ->expectsOutput('No orphan locations found.')
        ->assertSuccessful();

    expect(Location::where('name', 'Claimed Venue Without Sessions')->exists())->toBeTrue();
});

it('respects hours option for age cutoff', function () {
    // Create an orphan that's 12 hours old
    Location::factory()->create([
        'source' => 'manual',
        'name' => '12h Orphan',
        'city' => 'Old',
        'created_at' => now()->subHours(12),
    ]);

    // Default cutoff is 24h — should NOT be deleted
    $this->artisan('locations:prune-orphans')
        ->expectsOutput('No orphan locations found.')
        ->assertSuccessful();

    // With 10h cutoff — should be deleted
    $this->artisan('locations:prune-orphans', ['--hours' => 10])
        ->expectsOutput('Deleted 1 orphan location(s).')
        ->assertSuccessful();
});

it('dry-run does not delete anything', function () {
    $this->captureLogRecords();

    Location::factory()->create([
        'source' => 'manual',
        'name' => 'Dry Run Orphan',
        'city' => 'Test',
        'created_at' => now()->subDays(2),
    ]);

    // One expectation per printed line: each doWrite call satisfies at most one.
    $this->artisan('locations:prune-orphans', ['--dry-run' => true])
        ->expectsOutputToContain('[DRY-RUN] Would delete 1 orphan location(s):')
        ->expectsOutputToContain('Dry Run Orphan')
        ->assertSuccessful();

    expect(Location::where('name', 'Dry Run Orphan')->exists())->toBeTrue()
        ->and($this->logRecord('locations.prune')['context']['deleted_ids'])->toBe([]);
});

it('does not delete locations referenced by campaigns', function () {
    $owner = User::factory()->create();
    $system = GameSystem::factory()->create();

    $campaignLocation = Location::factory()->create([
        'source' => 'manual',
        'name' => 'Campaign Location',
        'city' => 'Test',
        'created_at' => now()->subDays(2),
    ]);

    Campaign::create([
        'owner_id' => $owner->id,
        'game_system_id' => $system->id,
        'name' => ['en' => 'Test Campaign'],
        'description' => ['en' => 'Test'],
        'session_duration' => 2,
        'status' => 'active',
        'recurrence' => 'weekly',
        'time_of_day' => '19:00',
        'language' => 'en',
        'location_id' => $campaignLocation->id,
    ]);

    $this->artisan('locations:prune-orphans')
        ->expectsOutput('No orphan locations found.')
        ->assertSuccessful();

    expect(Location::where('name', 'Campaign Location')->exists())->toBeTrue();
});

it('rejects an invalid --hours and preserves data instead of widening the delete window', function () {
    // A manual-source orphan older than 24h that a valid run would delete.
    Location::factory()->create([
        'source' => 'manual',
        'name' => 'Guard Test Orphan',
        'city' => 'Nowhere',
        'created_at' => now()->subDays(2),
    ]);

    // --hours=0 removes the just-created safety margin: subHours(0) == now(),
    // so `created_at < now` matches every orphan regardless of age, deleting
    // locations created moments ago that have not yet been linked to a
    // game/event/campaign. Reject before the query runs. Also exercise
    // non-numeric / negative / fractional inputs.
    foreach (['0', 'abc', '-1', '2.5'] as $badHours) {
        $this->artisan("locations:prune-orphans --hours={$badHours}")
            ->assertFailed();
    }

    // Data preserved: the orphan survives every invalid invocation.
    expect(Location::where('name', 'Guard Test Orphan')->exists())->toBeTrue();
});

it('logs the pruned count and the ids it deleted', function () {
    $this->captureLogRecords();

    $orphans = Location::factory()->count(2)->create([
        'source' => 'venue',
        'is_verified' => false,
        'created_at' => now()->subDays(2),
    ]);

    $this->artisan('locations:prune-orphans')->assertSuccessful();

    $expectedIds = $orphans->modelKeys();
    sort($expectedIds);

    $record = $this->logRecord('locations.prune');
    expect($record)->not->toBeNull()
        ->and($record['context']['count'])->toBe(2)
        ->and($record['context']['deleted'])->toBe(2)
        ->and($record['context']['deleted_ids'])->toBe($expectedIds)
        ->and($record['context']['dry_run'])->toBeFalse()
        ->and($record['context']['hours'])->toBe(24);
});

it('is scheduled nightly with an overlap guard', function () {
    // The scheduler entry is the other half of the prune (D361): a deleted
    // chain call here fails this pin, not production.
    $event = collect(ScheduleInventory::events())
        ->first(fn (Event $event): bool => TaskIdentity::command($event) === 'locations:prune-orphans');

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('10 4 * * *')
        ->and($event->onOneServer)->toBeTrue()
        ->and($event->withoutOverlapping)->toBeTrue();
});
