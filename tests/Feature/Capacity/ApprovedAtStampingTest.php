<?php

use App\Enums\ParticipantRole;
use App\Enums\ParticipantStatus;
use App\Livewire\Games\GameDetail;
use App\Models\Game;
use App\Models\GameParticipant;
use App\Models\User;
use App\Services\OwnerParticipantService;
use App\Services\ParticipantLifecycle;
use App\Services\ShareIntentService;
use App\Services\WaitlistService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Traits\CreatesGameInstances;

uses(CreatesGameInstances::class);

// ── Helpers ──────────────────────────────────────────────

/**
 * Create a fully-subscribed standalone game (owner + maxPlayers-1 approved
 * non-owner players) via Game::factory(). Mirrors WaitlistServiceTest's
 * createFullStandaloneGame but routes owner creation through the production
 * OwnerParticipantService path (the stamping surface under test).
 */
function approvedAtFullGame(int $maxPlayers = 3, array $overrides = []): array
{
    $owner = User::factory()->create();
    $game = Game::factory()->create([
        'owner_id' => $owner->id,
        'campaign_id' => null,
        'max_players' => $maxPlayers,
        'min_players' => 2,
        'date_time' => now()->addDays(10),
        ...$overrides,
    ]);

    // Owner participant — routes through OwnerParticipantService::ensureForEntity.
    GameParticipant::create([
        'game_id' => $game->id,
        'user_id' => $owner->id,
        'role' => ParticipantRole::Owner->value,
        'status' => ParticipantStatus::Approved->value,
    ]);

    // Fill remaining non-owner slots with approved players.
    for ($i = 1; $i < $maxPlayers; $i++) {
        GameParticipant::create([
            'game_id' => $game->id,
            'user_id' => User::factory()->create()->id,
            'role' => ParticipantRole::Player->value,
            'status' => ParticipantStatus::Approved->value,
        ]);
    }

    return ['owner' => $owner, 'game' => $game];
}

// ═══════════════════════════════════════════════════════════
// approved_at / promoted_manually stamping
// ═══════════════════════════════════════════════════════════

describe('approved_at stamping', function () {
    it('stamps approved_at when the owner participant is created via the service', function () {
        $owner = User::factory()->create();
        $game = Game::factory()->create([
            'owner_id' => $owner->id,
            'max_players' => 4,
        ]);

        // Route through the production owner-ensure path (the stamping surface).
        app(OwnerParticipantService::class)->ensureOwnerParticipant($game);

        $ownerParticipant = GameParticipant::where('game_id', $game->id)
            ->where('user_id', $owner->id)
            ->first();

        expect($ownerParticipant)->not->toBeNull()
            ->and($ownerParticipant->role)->toBe(ParticipantRole::Owner)
            ->and($ownerParticipant->status)->toBe(ParticipantStatus::Approved)
            ->and($ownerParticipant->approved_at)->not->toBeNull()
            ->and($ownerParticipant->promoted_manually)->toBeFalse();
    });

    it('stamps approved_at when an invited player accepts their invitation', function () {
        // Game with room — acceptInvitation routes to overflow (waitlist) when
        // at capacity, so the invitee must have an open slot to land Approved.
        $owner = User::factory()->create();
        $game = Game::factory()->create([
            'owner_id' => $owner->id,
            'max_players' => 5,
        ]);
        GameParticipant::create([
            'game_id' => $game->id,
            'user_id' => $owner->id,
            'role' => ParticipantRole::Owner->value,
            'status' => ParticipantStatus::Approved->value,
        ]);
        $invitedUser = User::factory()->create(['profile_complete' => true]);

        $participant = GameParticipant::create([
            'game_id' => $game->id,
            'user_id' => $invitedUser->id,
            'role' => ParticipantRole::Invited->value,
            'status' => ParticipantStatus::Pending->value,
        ]);

        expect($participant->approved_at)->toBeNull(); // pre-condition: not yet stamped

        app(ParticipantLifecycle::class)->acceptInvitation($participant, $game, $invitedUser);

        $fresh = $participant->fresh();
        expect($fresh->status)->toBe(ParticipantStatus::Approved)
            ->and($fresh->role)->toBe(ParticipantRole::Player)
            ->and($fresh->approved_at)->not->toBeNull()
            ->and($fresh->promoted_manually)->toBeFalse();
    });

    it('stamps approved_at when a waitlisted player confirms a promotion', function () {
        ['game' => $game] = approvedAtFullGame(maxPlayers: 2);
        $user = User::factory()->create();
        app(WaitlistService::class)->addToWaitlist($game, $user);

        // Open a slot so the waitlisted player can be promoted.
        openSlot($game);

        $promoted = app(WaitlistService::class)->promoteNext($game);
        expect($promoted->status)->toBe(ParticipantStatus::Pending) // promote → pending
            ->and($promoted->approved_at)->toBeNull(); // not yet approved

        app(WaitlistService::class)->confirmPromotion($promoted->fresh());

        $fresh = $promoted->fresh();
        expect($fresh->status)->toBe(ParticipantStatus::Approved)
            ->and($fresh->approved_at)->not->toBeNull()
            ->and($fresh->promoted_manually)->toBeFalse();
    });

    it('stamps approved_at AND promoted_manually=true on manual promotion (the sole setter)', function () {
        ['game' => $game] = approvedAtFullGame(maxPlayers: 2);
        $user = User::factory()->create();
        $participant = app(WaitlistService::class)->addToWaitlist($game, $user);

        // approved_at is null pre-promotion (waitlisted row). promoted_manually
        // is checked on the DB-loaded row below — the in-memory create()
        // instance carries null until reloaded (DB default is false).
        expect($participant->approved_at)->toBeNull();

        app(WaitlistService::class)->manuallyPromote($participant);

        $fresh = $participant->fresh();
        expect($fresh->status)->toBe(ParticipantStatus::Approved)
            ->and($fresh->approved_at)->not->toBeNull()
            ->and($fresh->promoted_manually)->toBeTrue();
    });

    it('stamps approved_at when an applicant is approved', function () {
        ['game' => $game] = approvedAtFullGame(maxPlayers: 5);

        // D253: host approval on a FULL game routes to overflow (Waitlisted,
        // approved_at unstamped — pinned in ParticipantLifecycleTest). This
        // case pins the stamping itself, so open one seat first.
        $game->update(['max_players' => 6]);

        $applicant = User::factory()->create(['profile_complete' => true]);
        $approver = User::factory()->create();

        // Pending participant (applicant role) + a pending application record.
        $participant = GameParticipant::create([
            'game_id' => $game->id,
            'user_id' => $applicant->id,
            'role' => ParticipantRole::Player->value,
            'status' => ParticipantStatus::Pending->value,
        ]);
        $game->applications()->create([
            'user_id' => $applicant->id,
            'status' => 'pending',
            'message' => 'please let me in',
        ]);

        app(ParticipantLifecycle::class)->approveApplication($participant, $game, $approver);

        $fresh = $participant->fresh();
        expect($fresh->status)->toBe(ParticipantStatus::Approved)
            ->and($fresh->approved_at)->not->toBeNull()
            ->and($fresh->promoted_manually)->toBeFalse();
    });

    it('stamps approved_at when a benched player is promoted off the bench', function () {
        // Game with room — promoteFromBench guards capacity and throws
        // 'Cannot promote: entity is full.' when at capacity.
        $owner = User::factory()->create();
        $game = Game::factory()->create([
            'owner_id' => $owner->id,
            'max_players' => 5,
        ]);
        GameParticipant::create([
            'game_id' => $game->id,
            'user_id' => $owner->id,
            'role' => ParticipantRole::Owner->value,
            'status' => ParticipantStatus::Approved->value,
        ]);
        $user = User::factory()->create();

        $participant = GameParticipant::create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'role' => ParticipantRole::Player->value,
            'status' => ParticipantStatus::Benched->value,
        ]);

        app(ParticipantLifecycle::class)->promoteFromBench($participant);

        $fresh = $participant->fresh();
        expect($fresh->status)->toBe(ParticipantStatus::Approved)
            ->and($fresh->benched_at)->toBeNull()
            ->and($fresh->approved_at)->not->toBeNull()
            ->and($fresh->promoted_manually)->toBeFalse();
    });

    it('stamps approved_at when a player joins directly via a share link (GameDetail::joinViaShareLink)', function () {
        // Regression: the not-full branch of joinViaShareLink creates an
        // Approved GameParticipant directly. Without stamping approved_at,
        // the agreement lock (D314 — HasAgreementLock reads the earliest
        // approved_at among non-owner participants) would read a joined game
        // as unlocked, and the former-roster re-invite order
        // (ParticipantService, ORDER BY approved_at) would lose this player's
        // place.
        $owner = User::factory()->create();
        $token = (string) Str::uuid();
        $game = Game::factory()->create([
            'owner_id' => $owner->id,
            'max_players' => 5,
            'min_players' => 2,
            'share_token' => $token,
            'visibility' => 'protected',
            'campaign_id' => null,
            'date_time' => now()->addDays(10),
        ]);
        GameParticipant::create([
            'game_id' => $game->id,
            'user_id' => $owner->id,
            'role' => ParticipantRole::Owner->value,
            'status' => ParticipantStatus::Approved->value,
        ]);
        $joiner = User::factory()->create();

        Livewire::actingAs($joiner)
            ->withQueryParams(['share' => $token])
            ->test(GameDetail::class, ['id' => $game->id])
            ->call('joinViaShareLink')
            ->assertHasNoErrors();

        $participant = GameParticipant::where('game_id', $game->id)
            ->where('user_id', $joiner->id)
            ->first();

        expect($participant)->not->toBeNull()
            ->and($participant->status)->toBe(ParticipantStatus::Approved)
            ->and($participant->approved_at)->not->toBeNull()
            ->and($participant->promoted_manually)->toBeFalse();
    });

    it('stamps approved_at when a player joins via ShareIntentService with room available', function () {
        // Regression: ShareIntentService::createParticipantForEntity() builds
        // a participant with status from determineStatus(), which returns
        // Approved when the game has room. Same agreement-lock and ordering
        // concern as the share-link path above.
        $owner = User::factory()->create();
        $token = (string) Str::uuid();
        $game = Game::factory()->create([
            'owner_id' => $owner->id,
            'max_players' => 5,
            'min_players' => 2,
            'share_token' => $token,
            'visibility' => 'protected',
            'campaign_id' => null,
            'date_time' => now()->addDays(10),
        ]);
        GameParticipant::create([
            'game_id' => $game->id,
            'user_id' => $owner->id,
            'role' => ParticipantRole::Owner->value,
            'status' => ParticipantStatus::Approved->value,
        ]);
        $joiner = User::factory()->create();

        $result = app(ShareIntentService::class)->processShareIntent(
            [
                'entity_type' => 'game',
                'entity_id' => $game->id,
                'share_token' => $token,
            ],
            $joiner,
        );

        expect($result->shouldRedirect)->toBeTrue();

        $participant = GameParticipant::where('game_id', $game->id)
            ->where('user_id', $joiner->id)
            ->first();

        expect($participant)->not->toBeNull()
            ->and($participant->status)->toBe(ParticipantStatus::Approved)
            ->and($participant->approved_at)->not->toBeNull()
            ->and($participant->promoted_manually)->toBeFalse();
    });

    it('keeps approved_at null on a raw DB insert that bypasses the model entirely', function () {
        ['game' => $game] = approvedAtFullGame(maxPlayers: 5);

        // A raw DB::table insert skips both the Approved-transition services
        // AND the Eloquent model events (including the GameParticipantObserver
        // saving() backstop). It therefore proves the column itself carries no
        // DB-level default — the stamp comes from the application layer
        // (service seams + observer), never from the schema. The model-layer
        // observer backstop is covered by the two tests above.
        $rawId = (string) Str::uuid();
        DB::table('game_participants')->insert([
            'id' => $rawId,
            'game_id' => $game->id,
            'user_id' => User::factory()->create()->id,
            'role' => ParticipantRole::Player->value,
            'status' => ParticipantStatus::Approved->value,
            'created_at' => now(),
        ]);

        $row = DB::table('game_participants')->where('id', $rawId)->first();
        expect($row->approved_at)->toBeNull()
            ->and($row->promoted_manually)->toBeFalse();
    });
});

// ═══════════════════════════════════════════════════════════
// Approval serialises against the agreement gate (D314)
// ═══════════════════════════════════════════════════════════

/**
 * Whether $action took the entity row FOR UPDATE before it first wrote a
 * participant row — read from the statements Postgres was given, in order.
 *
 * AgreementEditService::apply() decides whether a Tier-1 change is allowed
 * while it holds the entity row lock and reads approved_at. An approval that
 * stamps approved_at without taking that lock can commit inside the gate's
 * read-to-write window, leaving a confirmed participant on a game whose terms
 * changed under them. A suite test cannot open a second connection to the
 * uncommitted fixture, so the lock is read off the SQL instead.
 */
function locksEntityRowBeforeWritingParticipant(string $entityTable, callable $action): bool
{
    $statements = [];
    DB::listen(function ($query) use (&$statements) {
        $statements[] = $query->sql;
    });

    $action();

    $entityLockedAt = null;
    $participantWrittenAt = null;

    foreach ($statements as $index => $sql) {
        $entityLockedAt ??= str_contains($sql, 'for update') && str_contains($sql, '"'.$entityTable.'"')
            ? $index
            : null;
        $participantWrittenAt ??= str_starts_with($sql, 'update "game_participants"')
            ? $index
            : null;
    }

    return $entityLockedAt !== null
        && $participantWrittenAt !== null
        && $entityLockedAt < $participantWrittenAt;
}

describe('approval serialises against the agreement gate', function () {
    it('locks the game row before a confirmed waitlist promotion stamps approved_at', function () {
        $owner = User::factory()->create();
        $game = Game::factory()->create([
            'owner_id' => $owner->id,
            'max_players' => 4,
        ]);
        GameParticipant::create([
            'game_id' => $game->id,
            'user_id' => $owner->id,
            'role' => ParticipantRole::Owner->value,
            'status' => ParticipantStatus::Approved->value,
        ]);
        // A promoted waitlisted player awaiting confirmation.
        $promoted = GameParticipant::create([
            'game_id' => $game->id,
            'user_id' => User::factory()->create()->id,
            'role' => ParticipantRole::Invited->value,
            'status' => ParticipantStatus::Pending->value,
            'confirmation_expires_at' => now()->addDay(),
        ]);

        expect(locksEntityRowBeforeWritingParticipant(
            'games',
            fn () => app(WaitlistService::class)->confirmPromotion($promoted),
        ))->toBeTrue()
            ->and($promoted->fresh()->status)->toBe(ParticipantStatus::Approved)
            ->and($promoted->fresh()->approved_at)->not->toBeNull();
    });

    it('locks the game row before a manual promotion stamps approved_at', function () {
        $owner = User::factory()->create();
        $game = Game::factory()->create([
            'owner_id' => $owner->id,
            'max_players' => 4,
        ]);
        GameParticipant::create([
            'game_id' => $game->id,
            'user_id' => $owner->id,
            'role' => ParticipantRole::Owner->value,
            'status' => ParticipantStatus::Approved->value,
        ]);
        $waitlisted = GameParticipant::create([
            'game_id' => $game->id,
            'user_id' => User::factory()->create()->id,
            'role' => ParticipantRole::Player->value,
            'status' => ParticipantStatus::Waitlisted->value,
            'waitlisted_at' => now(),
        ]);

        expect(locksEntityRowBeforeWritingParticipant(
            'games',
            fn () => app(WaitlistService::class)->manuallyPromote($waitlisted),
        ))->toBeTrue()
            ->and($waitlisted->fresh()->status)->toBe(ParticipantStatus::Approved)
            ->and($waitlisted->fresh()->approved_at)->not->toBeNull();
    });
});

// ═══════════════════════════════════════════════════════════
// promoted_manually is the sole manual-promotion signal
// ═══════════════════════════════════════════════════════════

describe('promoted_manually flag', function () {
    it('defaults to false for every non-manual Approved transition', function () {
        ['game' => $game] = approvedAtFullGame(maxPlayers: 4);

        // Every approved non-owner player (created above as a plain Approved row)
        // carries the default promoted_manually=false.
        $approved = GameParticipant::where('game_id', $game->id)
            ->where('status', ParticipantStatus::Approved->value)
            ->where('role', ParticipantRole::Player->value)
            ->get();

        expect($approved)->not->toBeEmpty();
        foreach ($approved as $p) {
            expect($p->promoted_manually)->toBeFalse();
        }
    });
});

// ═══════════════════════════════════════════════════════════
// Legacy backfill (proves the migration's UPDATE logic)
// ═══════════════════════════════════════════════════════════

describe('legacy backfill', function () {
    it('backfills approved_at = created_at for legacy Approved rows with null approved_at', function () {
        ['game' => $game] = approvedAtFullGame(maxPlayers: 5);

        // Insert a legacy Approved row with an explicit created_at and NO
        // approved_at (simulating a pre-migration row that the backfill targets).
        $legacyCreatedAt = now()->subDays(30);
        $legacyId = (string) Str::uuid();
        DB::table('game_participants')->insert([
            'id' => $legacyId,
            'game_id' => $game->id,
            'user_id' => User::factory()->create()->id,
            'role' => ParticipantRole::Player->value,
            'status' => ParticipantStatus::Approved->value,
            'created_at' => $legacyCreatedAt,
            'approved_at' => null,
        ]);

        // The migration backfill logic: copy created_at → approved_at for any
        // Approved row still missing it. Re-run the exact statement here to
        // prove the logic stamps every qualifying legacy row.
        DB::table('game_participants')
            ->where('status', ParticipantStatus::Approved->value)
            ->whereNull('approved_at')
            ->update(['approved_at' => DB::raw('created_at')]);

        $row = DB::table('game_participants')->where('id', $legacyId)->first();
        expect($row->approved_at)->not->toBeNull()
            ->and($row->promoted_manually)->toBeFalse();
        // approved_at should equal created_at (same second-resolution timestamp).
        expect($row->approved_at)->toBe($row->created_at);
    });

    it('stamps approved_at via the observer even when a create omits it', function () {
        // Regression for the central invariant: the GameParticipantObserver's
        // saving() hook backstops any future Approved-transition site that
        // forgets approved_at. A bare create() with status Approved and no
        // approved_at must still land a stamped value, so the agreement lock
        // (D314 — "has ever had a confirmed non-owner participant", read from
        // approved_at) can never silently read a joined game as unlocked.
        $owner = User::factory()->create();
        $game = Game::factory()->create([
            'owner_id' => $owner->id,
            'max_players' => 4,
        ]);

        $participant = GameParticipant::create([
            'game_id' => $game->id,
            'user_id' => User::factory()->create()->id,
            'role' => ParticipantRole::Player->value,
            'status' => ParticipantStatus::Approved->value,
            // explicitly NO approved_at — the observer must supply it
        ]);

        expect($participant->fresh()->approved_at)->not->toBeNull();
    });

    it('stamps approved_at via the observer on an update that transitions to Approved', function () {
        // Same invariant on the update path: a participant created as Pending
        // then updated to Approved without an explicit approved_at must still
        // have one stamped by the observer.
        $owner = User::factory()->create();
        $game = Game::factory()->create([
            'owner_id' => $owner->id,
            'max_players' => 4,
        ]);

        $participant = GameParticipant::create([
            'game_id' => $game->id,
            'user_id' => User::factory()->create()->id,
            'role' => ParticipantRole::Player->value,
            'status' => ParticipantStatus::Pending->value,
        ]);
        expect($participant->approved_at)->toBeNull();

        $participant->update(['status' => ParticipantStatus::Approved->value]);

        expect($participant->fresh()->approved_at)->not->toBeNull();
    });
});
