<?php

use App\Dto\CapacityChangeResult;
use App\Dto\CapacityUpdateResult;
use App\Enums\GameStatus;
use App\Enums\ParticipantRole;
use App\Enums\ParticipantStatus;
use App\Models\Game;
use App\Models\GameParticipant;
use App\Models\GameSystem;
use App\Models\User;
use App\Notifications\EntityUpdated;
use App\Services\AttendanceResolutionService;
use App\Services\CapacityService;
use App\Services\OwnerParticipantService;
use App\Services\ReliabilityScoreService;
use App\Services\WaitlistService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Traits\CreatesGameInstances;

uses(CreatesGameInstances::class);

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->gameSystem = GameSystem::factory()->create();
    $this->service = app(CapacityService::class);
});

// ── Helpers ──────────────────────────────────────────────

/**
 * Create a waitlisted participant directly (requires the game to be at
 * capacity). Named uniquely to avoid colliding with the WaitlistGameDetailTest
 * helper of the same intent (Pest loads helpers into global scope).
 */
function addWaitlistedPlayer(Game $game): GameParticipant
{
    return GameParticipant::create([
        'game_id' => $game->id,
        'user_id' => User::factory()->create()->id,
        'role' => ParticipantRole::Player->value,
        'status' => ParticipantStatus::Waitlisted->value,
        'waitlisted_at' => now(),
    ]);
}

/**
 * Seat an approved player the way a row written before approved_at existed
 * looks: a raw insert, so the saving() observer never stamps it. The player is
 * approved, yet the game's agreement is not locked.
 */
function addUnstampedApprovedPlayer(Game $game): void
{
    DB::table('game_participants')->insert([
        'id' => (string) Str::uuid(),
        'game_id' => $game->id,
        'user_id' => User::factory()->create()->id,
        'role' => ParticipantRole::Player->value,
        'status' => ParticipantStatus::Approved->value,
        'created_at' => now(),
    ]);
}

/**
 * Assert a host DECREASE on an agreement-locked game is refused whole (D313
 * Tier 1 / D314): the premise (the game really is locked), the LOCKED outcome
 * with the agreement-lock key — no field error, no success flash — and
 * nothing written or displaced. The fixtures that use this have
 * no waitlisted players to begin with.
 *
 * @param  int  $currentMax  The capacity before the call; it must still stand afterwards.
 * @param  int  $requestedMax  The lower max the host asked for.
 */
function expectAgreementLockedDecrease(CapacityUpdateResult $result, Game $game, int $currentMax, int $requestedMax): void
{
    // Premise first: on an unlocked game the assertions below would prove nothing.
    expect($game->isAgreementLocked())->toBeTrue();

    expect($result->outcome)->toBe(CapacityUpdateResult::LOCKED)
        ->and($result->newMax)->toBe($requestedMax)
        ->and($result->errorKey)->toBe('games.error_agreement_locked')
        ->and($result->errorField())->toBeNull()
        ->and($result->isFieldError())->toBeFalse()
        ->and($result->flashKey)->toBeNull();

    expect($game->fresh()->max_players)->toBe($currentMax)
        ->and(countStatus($game->fresh(), ParticipantStatus::Waitlisted))->toBe(0);
}

// ═══════════════════════════════════════════════════════════
// increase()
// ═══════════════════════════════════════════════════════════

describe('increase', function () {
    it('tells the approved players about the increase, as the edit mode does', function () {
        // D313 lists a capacity increase as Tier 2 — editable, participants
        // notified — and AgreementEditService::apply() already announces it
        // when the host raises the cap through the edit mode. The outcome for
        // a player must not depend on which control the host used.
        $game = $this->createFullGame($this->owner, $this->gameSystem, maxPlayers: 3);
        $player = GameParticipant::query()
            ->where('game_id', $game->id)
            ->where('user_id', '!=', $this->owner->id)
            ->first()
            ->user;
        Notification::fake();

        $this->service->increase($game, 5);

        Notification::assertSentTo(
            $player,
            EntityUpdated::class,
            fn (EntityUpdated $notification) => $notification->changedColumns === ['max_players'],
        );
        Notification::assertNotSentTo($this->owner, EntityUpdated::class);
    });

    it('raises max_players and auto-promotes waitlisted players to Pending', function () {
        // Full game (max=3): owner + 2 approved.
        $game = $this->createFullGame($this->owner, $this->gameSystem, maxPlayers: 3);

        // Two waitlisted players (game is at capacity, so waitlist is valid).
        $waitlisted1 = addWaitlistedPlayer($game);
        $waitlisted2 = addWaitlistedPlayer($game);
        expect(countStatus($game, ParticipantStatus::Waitlisted))->toBe(2);

        $result = $this->service->increase($game, 5);

        // Both waitlisted players should now be Pending (confirmation window),
        // and max_players should be 5.
        expect($result)->toBeInstanceOf(CapacityChangeResult::class)
            ->and($result->oldMax)->toBe(3)
            ->and($result->newMax)->toBe(5)
            ->and($result->promotedCount)->toBe(2)
            ->and($game->fresh()->max_players)->toBe(5)
            ->and(countStatus($game->fresh(), ParticipantStatus::Waitlisted))->toBe(0)
            ->and(countStatus($game->fresh(), ParticipantStatus::Pending))->toBe(2)
            ->and(countStatus($game->fresh(), ParticipantStatus::Approved))->toBe(3);

        // The two originally-waitlisted players must now be Pending.
        expect($waitlisted1->fresh()->status)->toBe(ParticipantStatus::Pending)
            ->and($waitlisted2->fresh()->status)->toBe(ParticipantStatus::Pending);
    });

    it('is a no-op for promotions on an unlimited game (no waitlist to fill)', function () {
        // games.max_players is NOT NULL (migration 2026_04_28_100003), so
        // "unlimited" is represented as max_players=0 — the value
        // HasCapacity::isAtCapacity() treats as unlimited (`! $this->max_players`).
        // createFullGame still seats owner + (maxPlayers-1) approved, but an
        // unlimited game never fills, so it has no waitlist.
        $game = $this->createFullGame($this->owner, $this->gameSystem, maxPlayers: 3, overrides: [
            'max_players' => 0,
        ]);
        expect($game->max_players)->toBe(0);

        $result = $this->service->increase($game, 5);

        // No crash, no promotions (there is no waitlist on an unlimited game).
        expect($result->promotedCount)->toBe(0)
            ->and($result->oldMax)->toBe(0)
            ->and($result->newMax)->toBe(5)
            ->and(countStatus($game->fresh(), ParticipantStatus::Pending))->toBe(0)
            ->and(countStatus($game->fresh(), ParticipantStatus::Approved))->toBe(3);
    });

    it('rejects newMax of 0 with InvalidArgumentException (0=unlimited footgun)', function () {
        $game = $this->createFullGame($this->owner, $this->gameSystem, maxPlayers: 3);

        expect(fn () => $this->service->increase($game, 0))
            ->toThrow(InvalidArgumentException::class);

        // max_players must be unchanged.
        expect($game->fresh()->max_players)->toBe(3);
    });
});

// ═══════════════════════════════════════════════════════════
// decrease() — the silent branch, the only decrease there is (D340)
// ═══════════════════════════════════════════════════════════

describe('decrease', function () {
    it('rejects a non-positive newMax at the service boundary (parity with increase)', function () {
        $game = $this->createFullGame($this->owner, $this->gameSystem, maxPlayers: 3);

        expect(fn () => $this->service->decrease($game, 0))
            ->toThrow(InvalidArgumentException::class);
    });

    it('silently lowers max_players above the approved count with no roster change', function () {
        // approved=2 (owner + 1), max overridden to 4.
        $game = $this->createFullGame($this->owner, $this->gameSystem, maxPlayers: 2, overrides: [
            'max_players' => 4,
        ]);
        expect($game->approvedParticipantCount())->toBe(2)
            ->and($game->max_players)->toBe(4);

        $result = $this->service->decrease($game, 3);

        expect($result->oldMax)->toBe(4)
            ->and($result->newMax)->toBe(3)
            ->and($result->promotedCount)->toBe(0)
            ->and($game->fresh()->max_players)->toBe(3)
            ->and(countStatus($game->fresh(), ParticipantStatus::Approved))->toBe(2)
            ->and(countStatus($game->fresh(), ParticipantStatus::Waitlisted))->toBe(0)
            ->and(countStatus($game->fresh(), ParticipantStatus::Pending))->toBe(0);
    });

    it('silently lowers max_players to exactly the approved count', function () {
        // approved=2 (owner + 1), max overridden to 4.
        $game = $this->createFullGame($this->owner, $this->gameSystem, maxPlayers: 2, overrides: [
            'max_players' => 4,
        ]);

        $result = $this->service->decrease($game, 2);

        // Decreasing to exactly the approved count is still a silent no-op for
        // the roster — no one is displaced until below the approved count.
        expect($result->newMax)->toBe(2)
            ->and($result->promotedCount)->toBe(0)
            ->and($game->fresh()->max_players)->toBe(2)
            ->and(countStatus($game->fresh(), ParticipantStatus::Approved))->toBe(2);
    });

    it('throws LogicException when newMax falls below the approved count — update() refuses it first', function () {
        // Full game (max=3): owner + 2 approved = 3 approved.
        $game = $this->createFullGame($this->owner, $this->gameSystem, maxPlayers: 3);
        expect($game->approvedParticipantCount())->toBe(3);

        try {
            $this->service->decrease($game, 1);
            $this->fail('Expected LogicException to be thrown.');
        } catch (LogicException $e) {
            // The message names the two counts the caller got wrong.
            expect($e->getMessage())->toContain('max_players to 1')
                ->toContain('3 approved participants');
        }

        // max_players must be unchanged — the transaction rolled back.
        expect($game->fresh()->max_players)->toBe(3)
            ->and(countStatus($game->fresh(), ParticipantStatus::Approved))->toBe(3);
    });

});

// ═══════════════════════════════════════════════════════════
// Observability: structured logs
// ═══════════════════════════════════════════════════════════

describe('observability', function () {
    it('emits a capacity.increase structured log with promoted count', function () {
        $game = $this->createFullGame($this->owner, $this->gameSystem, maxPlayers: 3);
        addWaitlistedPlayer($game);
        addWaitlistedPlayer($game);

        Log::shouldReceive('info')
            ->with('capacity.increase', Mockery::on(fn ($ctx) => $ctx['entity_id'] === $game->id
                && $ctx['old_max'] === 3
                && $ctx['new_max'] === 5
                && $ctx['promoted_count'] === 2
            ))
            ->once();
        // Suppress the unrelated waitlist.promoted/info & debug noise that the
        // delegated promoteAllOnCancel path emits.
        Log::shouldReceive('info')->zeroOrMoreTimes();
        Log::shouldReceive('warning')->zeroOrMoreTimes();
        Log::shouldReceive('debug')->zeroOrMoreTimes();

        $this->service->increase($game, 5);

        // Behavioral backstop: the capacity actually changed.
        expect($game->fresh()->max_players)->toBe(5);
    });

    it('emits a capacity.decrease structured log with displaced_count=0', function () {
        $game = $this->createFullGame($this->owner, $this->gameSystem, maxPlayers: 2, overrides: [
            'max_players' => 4,
        ]);

        Log::shouldReceive('info')
            ->with('capacity.decrease', Mockery::on(fn ($ctx) => $ctx['entity_id'] === $game->id
                && $ctx['old_max'] === 4
                && $ctx['new_max'] === 3
                && $ctx['displaced_count'] === 0
            ))
            ->once();
        Log::shouldReceive('info')->zeroOrMoreTimes();
        Log::shouldReceive('warning')->zeroOrMoreTimes();
        Log::shouldReceive('debug')->zeroOrMoreTimes();

        $this->service->decrease($game, 3);

        // Behavioral backstop: the capacity actually changed.
        expect($game->fresh()->max_players)->toBe(3);
    });
});

// ═══════════════════════════════════════════════════════════
// Reuses existing type-agnostic waitlist machinery
// ═══════════════════════════════════════════════════════════

it('delegates slot-filling to WaitlistService::promoteAllOnCancel (no reimplementation)', function () {
    $game = $this->createFullGame($this->owner, $this->gameSystem, maxPlayers: 3);
    addWaitlistedPlayer($game);

    // A partial mock asserts that increase() routes through promoteAllOnCancel
    // rather than reimplementing the promotion loop (MEM765 — the 7 Roster
    // onDeparture call sites depend on that single code path).
    $waitlist = Mockery::mock(WaitlistService::class);
    $waitlist->shouldReceive('promoteAllOnCancel')
        ->once()
        ->with(Mockery::on(fn (Game $g) => $g->id === $game->id && $g->max_players === 5));

    $service = new CapacityService($waitlist);
    $service->increase($game, 5);
});

/**
 * Create an Approved non-owner participant with an explicit approved_at and
 * optional waitlisted_at / promoted_manually flags.
 */
function addApprovedPlayer(Game $game, string $approvedAt, ?string $waitlistedAt = null, bool $promotedManually = false): GameParticipant
{
    return GameParticipant::create([
        'game_id' => $game->id,
        'user_id' => User::factory()->create()->id,
        'role' => ParticipantRole::Player->value,
        'status' => ParticipantStatus::Approved->value,
        'approved_at' => $approvedAt,
        'waitlisted_at' => $waitlistedAt,
        'promoted_manually' => $promotedManually,
    ]);
}

// ═══════════════════════════════════════════════════════════
// THE PROOF TEST — verified zero reliability penalty
// ═══════════════════════════════════════════════════════════

describe('zero-reliability-penalty proof', function () {
    it('waitlisted players incur ZERO reliability impact when attendance is later resolved', function () {
        // Seed: owner + 2 approved, and 2 players on the waitlist — the shape a
        // seat demotion used to leave behind, built with the factory state
        // instead (D340: a capacity change never moves anyone there).
        $game = Game::factory()->create([
            'owner_id' => $this->owner->id,
            'game_system_id' => $this->gameSystem->id,
            'status' => 'scheduled',
            'max_players' => 3,
            'min_players' => 2,
        ]);
        app(OwnerParticipantService::class)->ensureOwnerParticipant($game);

        $p1 = addApprovedPlayer($game, '2026-01-01 10:00:00');
        $p2 = addApprovedPlayer($game, '2026-02-01 10:00:00');
        // The factory's waitlisted() state leaves its default attendance_status
        // (Attended) in place; a real waitlisted row carries none.
        $waitlistedRow = [
            'game_id' => $game->id,
            'attendance_status' => null,
        ];
        $w3 = GameParticipant::factory()->waitlisted()->create($waitlistedRow);
        $w4 = GameParticipant::factory()->waitlisted()->create($waitlistedRow);

        $reliability = app(ReliabilityScoreService::class);

        // Capture each waitlisted player's score BEFORE the resolve.
        $scoreW3Before = $reliability->computeScore($w3->user);
        $scoreW4Before = $reliability->computeScore($w4->user);

        // Complete the game and run the consensus resolver.
        $game->fresh()->forceFill(['status' => GameStatus::Completed->value])->save();
        app(AttendanceResolutionService::class)->resolveGameAttendance($game->fresh());

        // Waitlisted players: attendance_status stays null — resolver only touches Approved.
        expect($w3->fresh()->attendance_status)->toBeNull()
            ->and($w4->fresh()->attendance_status)->toBeNull();

        // Reliability snapshot IDENTICAL before and after resolve — zero penalty.
        expect($reliability->computeScore($w3->user))->toBe($scoreW3Before)
            ->and($reliability->computeScore($w4->user))->toBe($scoreW4Before);

        // Sanity: the resolver DID run and resolve Approved players (proves the
        // exclusion is structural, not that the resolver no-op'd entirely).
        expect($p1->fresh()->attendance_status)->not->toBeNull()
            ->and($p2->fresh()->attendance_status)->not->toBeNull();

        // Post-resolution guard: decreasing capacity on an already-resolved game throws.
        expect(fn () => $this->service->decrease($game->fresh(), 2))
            ->toThrow(DomainException::class);
    });
});

// ═══════════════════════════════════════════════════════
// update() — the routed host entry point (M072/S05/T02)
// ═══════════════════════════════════════════════════════

describe('update', function () {
    it('refuses every change on a completed game with the terminal-state key', function () {
        $game = $this->createFullGame($this->owner, $this->gameSystem, maxPlayers: 3, overrides: [
            'status' => GameStatus::Completed->value,
        ]);

        $result = $this->service->update($game, 4);

        expect($result->outcome)->toBe(CapacityUpdateResult::REFUSED)
            ->and($result->errorKey)->toBe('games.error_capacity_game_completed')
            ->and($result->errorField())->toBeNull()
            ->and($result->isFieldError())->toBeFalse()
            ->and($game->fresh()->max_players)->toBe(3);
    });

    it('refuses every change once attendance is already resolved', function () {
        $game = $this->createFullGame($this->owner, $this->gameSystem, maxPlayers: 3, overrides: [
            'attendance_resolved_at' => now(),
        ]);

        $result = $this->service->update($game, 4);

        expect($result->outcome)->toBe(CapacityUpdateResult::REFUSED)
            ->and($result->errorKey)->toBe('games.error_capacity_game_completed')
            ->and($game->fresh()->max_players)->toBe(3);
    });

    it('rejects newMax = 0 with the 0=unlimited footgun key', function () {
        $game = $this->createFullGame($this->owner, $this->gameSystem, maxPlayers: 3);

        $result = $this->service->update($game, 0);

        expect($result->outcome)->toBe(CapacityUpdateResult::INVALID_MAX)
            ->and($result->errorKey)->toBe('games.error_capacity_zero_invalid')
            ->and($result->errorField())->toBe('capacityNewMax')
            ->and($game->fresh()->max_players)->toBe(3);
    });

    it('rejects newMax outside the 2..30 CreateGame parity range', function (int $outOfRange) {
        $game = $this->createFullGame($this->owner, $this->gameSystem, maxPlayers: 3);

        $result = $this->service->update($game, $outOfRange);

        expect($result->outcome)->toBe(CapacityUpdateResult::INVALID_MAX)
            ->and($result->errorKey)->toBe('games.error_capacity_range')
            ->and($result->errorField())->toBe('capacityNewMax')
            ->and($game->fresh()->max_players)->toBe(3);
    })->with([[1], [31]]);

    it('rejects newMax below the game min_players', function () {
        $game = $this->createFullGame($this->owner, $this->gameSystem, maxPlayers: 4, overrides: [
            'min_players' => 3,
        ]);

        $result = $this->service->update($game, 2);

        expect($result->outcome)->toBe(CapacityUpdateResult::INVALID_MAX)
            ->and($result->errorKey)->toBe('games.error_min_players_cannot_exceed_max_players')
            ->and($game->fresh()->max_players)->toBe(4);
    });

    it('routes an increase through increase() and selects the many flash', function () {
        $game = $this->createFullGame($this->owner, $this->gameSystem, maxPlayers: 3);
        addWaitlistedPlayer($game);
        addWaitlistedPlayer($game);

        $result = $this->service->update($game, 5);

        expect($result->outcome)->toBe(CapacityUpdateResult::INCREASED)
            ->and($result->promotedCount)->toBe(2)
            ->and($result->flashKey)->toBe('games.flash_capacity_increased_many')
            ->and($result->flashParams)->toBe(['max' => 5, 'count' => 2])
            ->and(countStatus($game->fresh(), ParticipantStatus::Pending))->toBe(2)
            ->and($game->fresh()->max_players)->toBe(5);
    });

    it('routes an increase with no waitlist to the none flash', function () {
        // Room to spare, so nobody ever waited: the increase has nobody to promote.
        $game = $this->createFullGame($this->owner, $this->gameSystem, maxPlayers: 2, overrides: [
            'max_players' => 5,
        ]);

        $result = $this->service->update($game, 6);

        expect($result->outcome)->toBe(CapacityUpdateResult::INCREASED)
            ->and($result->promotedCount)->toBe(0)
            ->and($result->flashKey)->toBe('games.flash_capacity_increased_none')
            ->and($result->flashParams)->toBe(['max' => 6])
            ->and($game->fresh()->max_players)->toBe(6);
    });

    it('returns UNCHANGED for newMax equal to the current max without writes', function () {
        $game = $this->createFullGame($this->owner, $this->gameSystem, maxPlayers: 3);

        $result = $this->service->update($game, 3);

        expect($result->outcome)->toBe(CapacityUpdateResult::UNCHANGED)
            ->and($result->newMax)->toBe(3)
            ->and($game->fresh()->max_players)->toBe(3)
            ->and(countStatus($game->fresh(), ParticipantStatus::Approved))->toBe(3);
    });

    // ── DECREASE on an agreement-locked game (M084, D314) ──────────────
    //
    // Every game that has a confirmed non-owner participant is agreement-locked
    // (HasAgreementLock), and a DECREASE is a Tier-1 change: it takes back part
    // of what those players agreed to. update() refuses it before any branch is
    // entered, so the decrease path is not reachable for a populated game. The
    // tests that used to assert the confirm/demote routing assert the refusal;
    // where a path is still live for an owner-only game, that coverage is kept
    // right next to it.

    it('refuses a silent decrease on an agreement-locked game instead of routing it through decrease()', function () {
        // approved=2 (owner + 1 confirmed player), max 4: room to spare, so
        // this is the shape that used to be the silent branch.
        $game = $this->createFullGame($this->owner, $this->gameSystem, maxPlayers: 2, overrides: [
            'max_players' => 4,
        ]);

        $result = $this->service->update($game, 3);

        expectAgreementLockedDecrease($result, $game, currentMax: 4, requestedMax: 3);
        expect(countStatus($game->fresh(), ParticipantStatus::Approved))->toBe(2);
    });

    // ── Unlimited capacity ──
    //
    // games.max_players is NOT NULL, so an unlimited game carries 0 — the value
    // HasCapacity reads as unlimited. Capping such a game takes capacity away,
    // whatever the bare numbers say.
    //
    it('refuses to cap an unlimited game on an agreement-locked game: taking "unlimited" away is a decrease', function () {
        $game = $this->createFullGame($this->owner, $this->gameSystem, maxPlayers: 3, overrides: [
            'max_players' => 0,
        ]);

        $result = $this->service->update($game, 5);

        expectAgreementLockedDecrease($result, $game, currentMax: 0, requestedMax: 5);
        expect(countStatus($game->fresh(), ParticipantStatus::Approved))->toBe(3);
    });

    it('caps an unlimited game through the silent decrease while nobody but the owner has joined', function () {
        $game = $this->createFullGame($this->owner, $this->gameSystem, maxPlayers: 1, overrides: [
            'max_players' => 0,
        ]);
        expect($game->isAgreementLocked())->toBeFalse();

        $result = $this->service->update($game, 5);

        expect($result->outcome)->toBe(CapacityUpdateResult::DECREASED)
            ->and($result->flashKey)->toBe('games.flash_capacity_decreased')
            ->and($result->errorKey)->toBeNull();
        expect($game->fresh()->max_players)->toBe(5);
    });

    it('routes a silent decrease through decrease() with the decreased flash while nobody but the owner has joined', function () {
        // maxPlayers: 1 seats no non-owner, so the agreement is still unlocked.
        $game = $this->createFullGame($this->owner, $this->gameSystem, maxPlayers: 1, overrides: [
            'max_players' => 4,
        ]);
        expect($game->isAgreementLocked())->toBeFalse()
            ->and($game->approvedParticipantCount())->toBe(1);

        // A partial mock keeps the real decrease() and proves the routing.
        $service = Mockery::mock(CapacityService::class, [app(WaitlistService::class)])
            ->makePartial();
        $service->shouldReceive('decrease')
            ->once()
            ->with(Mockery::on(fn (Game $g) => $g->id === $game->id), 3)
            ->passthru();

        $result = $service->update($game, 3);

        expect($result->outcome)->toBe(CapacityUpdateResult::DECREASED)
            ->and($result->flashKey)->toBe('games.flash_capacity_decreased')
            ->and($result->flashParams)->toBe(['max' => 3])
            ->and($result->errorKey)->toBeNull();
        expect($game->fresh()->max_players)->toBe(3)
            ->and(countStatus($game->fresh(), ParticipantStatus::Approved))->toBe(1)
            ->and(countStatus($game->fresh(), ParticipantStatus::Waitlisted))->toBe(0);
    });

    it('returns LOCKED — not a confirm preview — for a below-approved decrease on an agreement-locked game', function () {
        // max=3: owner + 2 approved. Decreasing to 2 would displace 1.
        $game = $this->createFullGame($this->owner, $this->gameSystem, maxPlayers: 3);

        $result = $this->service->update($game, 2);

        expectAgreementLockedDecrease($result, $game, currentMax: 3, requestedMax: 2);
        expect(countStatus($game->fresh(), ParticipantStatus::Approved))->toBe(3);
    });

    it('a decrease below the approved count on an agreement-locked game is refused, displaces nobody and notifies nobody', function () {
        // max=4: owner + 3 approved. Decreasing to 2 would displace 2.
        $game = $this->createFullGame($this->owner, $this->gameSystem, maxPlayers: 4);
        Notification::fake();

        $result = $this->service->update($game, 2);

        expectAgreementLockedDecrease($result, $game, currentMax: 4, requestedMax: 2);
        expect(countStatus($game->fresh(), ParticipantStatus::Approved))->toBe(4);
        Notification::assertNothingSent();
    });

    it('refuses the all-exempt overflow decrease on an agreement-locked game', function () {
        // owner + 3 manually-promoted members: approved=4, above the max of 3
        // already. However the roster is composed, a decrease on a locked game
        // is refused before anyone is counted.
        $game = Game::factory()->create([
            'owner_id' => $this->owner->id,
            'game_system_id' => $this->gameSystem->id,
            'status' => 'scheduled',
            'max_players' => 3,
            'min_players' => 2,
        ]);
        app(OwnerParticipantService::class)->ensureOwnerParticipant($game);
        addApprovedPlayer($game, '2026-01-01 10:00:00', promotedManually: true);
        addApprovedPlayer($game, '2026-02-01 10:00:00', promotedManually: true);
        addApprovedPlayer($game, '2026-03-01 10:00:00', promotedManually: true);
        Notification::fake();

        $result = $this->service->update($game, 2);

        expectAgreementLockedDecrease($result, $game, currentMax: 3, requestedMax: 2);
        expect(countStatus($game->fresh(), ParticipantStatus::Approved))->toBe(4);
        Notification::assertNothingSent();
    });

    it('maps a completion race on the increase path (DomainException from increase) to REFUSED', function () {
        $game = $this->createFullGame($this->owner, $this->gameSystem, maxPlayers: 3);

        // Partial mock: the game passes update()'s unlocked terminal guard
        // but flips to Completed inside increase()'s locked transaction.
        $service = Mockery::mock(CapacityService::class, [app(WaitlistService::class)])
            ->makePartial();
        $service->shouldReceive('increase')
            ->once()
            ->andThrow(new DomainException('Cannot adjust capacity on a completed game or after attendance has been resolved.'));

        $result = $service->update($game, 4);

        expect($result->outcome)->toBe(CapacityUpdateResult::REFUSED)
            ->and($result->errorKey)->toBe('games.error_capacity_game_completed')
            ->and($game->fresh()->max_players)->toBe(3);
    });

    it('never reaches decrease() on an agreement-locked game, whatever room the new max leaves', function () {
        // max=3 with one player since rejected: the remaining confirmed player
        // is what locks the agreement.
        $game = $this->createFullGame($this->owner, $this->gameSystem, maxPlayers: 3);
        GameParticipant::where('game_id', $game->id)
            ->where('status', ParticipantStatus::Approved->value)
            ->where('user_id', '!=', $game->owner_id)
            ->first()
            ->update(['status' => ParticipantStatus::Rejected->value]);

        $service = Mockery::mock(CapacityService::class, [app(WaitlistService::class)])
            ->makePartial();
        $service->shouldReceive('decrease')->never();

        $result = $service->update($game, 2);

        expectAgreementLockedDecrease($result, $game, currentMax: 3, requestedMax: 2);
    });

    it('never reaches decrease() on an agreement-locked game, so the silent-decrease completion race is closed', function () {
        $game = $this->createFullGame($this->owner, $this->gameSystem, maxPlayers: 3);

        $service = Mockery::mock(CapacityService::class, [app(WaitlistService::class)])
            ->makePartial();
        $service->shouldReceive('decrease')->never();

        $result = $service->update($game, 2);

        expectAgreementLockedDecrease($result, $game, currentMax: 3, requestedMax: 2);
    });

    it('maps a completion race on the silent-decrease path (DomainException from decrease) to REFUSED while nobody but the owner has joined', function () {
        // Owner-only: the game completes between update()'s unlocked terminal
        // guard and decrease()'s locked re-read.
        $game = $this->createFullGame($this->owner, $this->gameSystem, maxPlayers: 1, overrides: [
            'max_players' => 3,
        ]);

        $service = Mockery::mock(CapacityService::class, [app(WaitlistService::class)])
            ->makePartial();
        $service->shouldReceive('decrease')
            ->once()
            ->andThrow(new DomainException('Cannot adjust capacity on a completed game or after attendance has been resolved.'));

        $result = $service->update($game, 2);

        expect($result->outcome)->toBe(CapacityUpdateResult::REFUSED)
            ->and($result->errorKey)->toBe('games.error_capacity_game_completed');
        expect($game->fresh()->max_players)->toBe(3);
    });

    it('reports the terminal-state refusal, not the lock, for a decrease on a completed agreement-locked game', function () {
        // Guard order: the terminal state is checked before the agreement
        // lock, so the host hears why nothing can change at all.
        $game = $this->createFullGame($this->owner, $this->gameSystem, maxPlayers: 3, overrides: [
            'status' => GameStatus::Completed->value,
        ]);
        expect($game->isAgreementLocked())->toBeTrue();

        $result = $this->service->update($game, 2);

        expect($result->outcome)->toBe(CapacityUpdateResult::REFUSED)
            ->and($result->errorKey)->toBe('games.error_capacity_game_completed');
        expect($game->fresh()->max_players)->toBe(3);
    });

    it('emits one capacity.decrease_refused structured log naming the agreement lock', function () {
        $game = $this->createFullGame($this->owner, $this->gameSystem, maxPlayers: 3);

        // Strict: exactly one info record, naming the game and the two
        // capacities — no participant, no reason text.
        Log::shouldReceive('info')
            ->once()
            ->with('capacity.decrease_refused', Mockery::on(fn ($ctx) => $ctx === [
                'entity_id' => $game->id,
                'reason' => 'agreement_locked',
                'old_max' => 3,
                'new_max' => 2,
            ]));

        $this->service->update($game, 2);
    });

    it('refuses decrease() directly on a completed game (locked terminal-state guard)', function () {
        $game = $this->createFullGame($this->owner, $this->gameSystem, maxPlayers: 3);
        $game->update(['status' => GameStatus::Completed->value]);

        expect(fn () => $this->service->decrease($game, 2))
            ->toThrow(DomainException::class)
            ->and($game->fresh()->max_players)->toBe(3);
    });

    // ── The lock is decided again under the row lock ──────────

    it('refuses the decrease when an approval lands right after the unlocked read', function () {
        // Owner + one invited player who has not accepted: unlocked when update() reads it.
        $game = $this->createFullGame($this->owner, $this->gameSystem, maxPlayers: 1, overrides: [
            'max_players' => 3,
        ]);
        $invited = GameParticipant::create([
            'game_id' => $game->id,
            'user_id' => User::factory()->create()->id,
            'role' => ParticipantRole::Invited->value,
            'status' => ParticipantStatus::Pending->value,
        ]);
        expect($game->isAgreementLocked())->toBeFalse();

        // The invitation is accepted the moment that read is done — before the
        // row is locked for the write. The read is the lock predicate's own
        // query (HasAgreementLock::agreementLockedAt), so hook the statement.
        $acceptedDuring = false;
        DB::listen(function ($query) use (&$acceptedDuring, $invited): void {
            if ($acceptedDuring || ! str_contains($query->sql, 'order by "approved_at" asc')) {
                return;
            }

            $acceptedDuring = true;
            $invited->update([
                'role' => ParticipantRole::Player->value,
                'status' => ParticipantStatus::Approved->value,
            ]);
        });

        $result = $this->service->update($game, 2);

        expect($acceptedDuring)->toBeTrue();
        expectAgreementLockedDecrease($result, $game, currentMax: 3, requestedMax: 2);
    });

    // ── A decrease below the approved count ──────────────────────
    //
    // Refused outright (D340): a capacity change never moves a player off the
    // roster. The agreement lock already covers every roster production
    // writes; this is the roster it does not — approved rows that predate
    // approved_at, so the game is unlocked while sitting above the new max.

    it('refuses a decrease below the approved count on a roster without approved_at stamps, and moves nobody', function () {
        $game = $this->createFullGame($this->owner, $this->gameSystem, maxPlayers: 1, overrides: [
            'max_players' => 3,
        ]);
        addUnstampedApprovedPlayer($game);
        addUnstampedApprovedPlayer($game);
        expect($game->isAgreementLocked())->toBeFalse();
        Notification::fake();

        $result = $this->service->update($game, 2);

        expect($result->outcome)->toBe(CapacityUpdateResult::LOCKED)
            ->and($result->errorKey)->toBe('games.error_agreement_locked')
            ->and($result->errorField())->toBeNull()
            ->and($result->flashKey)->toBeNull()
            ->and($game->fresh()->max_players)->toBe(3)
            ->and(countStatus($game->fresh(), ParticipantStatus::Approved))->toBe(3)
            ->and(countStatus($game->fresh(), ParticipantStatus::Waitlisted))->toBe(0);
        Notification::assertNothingSent();
    });

    it('emits one capacity.decrease_refused structured log naming the approved count', function () {
        $game = $this->createFullGame($this->owner, $this->gameSystem, maxPlayers: 1, overrides: [
            'max_players' => 3,
        ]);
        addUnstampedApprovedPlayer($game);
        addUnstampedApprovedPlayer($game);

        // Strict: exactly one info record, naming the game and the two
        // capacities — no participant, no reason text.
        Log::shouldReceive('info')
            ->once()
            ->with('capacity.decrease_refused', Mockery::on(fn ($ctx) => $ctx === [
                'entity_id' => $game->id,
                'reason' => 'below_approved_count',
                'old_max' => 3,
                'new_max' => 2,
            ]));

        $result = $this->service->update($game, 2);

        expect($result->outcome)->toBe(CapacityUpdateResult::LOCKED);
    });
});
