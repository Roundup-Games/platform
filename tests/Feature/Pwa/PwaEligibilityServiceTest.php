<?php

use App\Enums\ParticipantStatus;
use App\Enums\RelationshipType;
use App\Models\Campaign;
use App\Models\City;
use App\Models\Game;
use App\Models\GameParticipant;
use App\Models\User;
use App\Models\UserAppVisit;
use App\Models\UserRelationship;
use App\Services\PwaEligibilityService;

beforeEach(function () {
    $this->service = new PwaEligibilityService;

    // A hub for the base member's home area
    $this->hub = City::factory()->canonical()->create();

    // Base user that passes baseline checks by default: a complete profile
    // and a home area (D351) — a legacy location row no longer places anyone.
    $this->user = User::factory()->withHomeArea($this->hub)->create([
        'profile_complete' => true,
        'email_verified_at' => now(),
    ]);

    // Flush session cache between tests
    session()->flush();
});

// ── Trypass Events ─────────────────────────────────────

describe('Trypass events', function () {
    it('passes for user with upcoming game as owner within 7 days', function () {
        Game::factory()->create([
            'owner_id' => $this->user->id,
            'date_time' => now()->addDays(3),
        ]);

        $result = $this->service->isEligible($this->user);

        expect($result->eligible)->toBeTrue()
            ->and($result->source)->toBe('trypass')
            ->and($result->reason)->toBe('trypass_game_upcoming');
    })->group('smoke');

    it('passes for user with upcoming game as approved participant within 7 days', function () {
        $game = Game::factory()->create(['date_time' => now()->addDays(5)]);
        GameParticipant::factory()->create([
            'game_id' => $game->id,
            'user_id' => $this->user->id,
        ]);

        $result = $this->service->isEligible($this->user);

        expect($result->eligible)->toBeTrue()
            ->and($result->source)->toBe('trypass')
            ->and($result->reason)->toBe('trypass_game_upcoming');
    })->group('smoke');

    it('does not trypass for game beyond 7 days', function () {
        Game::factory()->create([
            'owner_id' => $this->user->id,
            'date_time' => now()->addDays(8),
            'created_at' => now()->subDay(),
        ]);

        $result = $this->service->isEligible($this->user);

        expect($result->source)->not->toBe('trypass');
    })->group('smoke');

    it('does not trypass for past game', function () {
        Game::factory()->create([
            'owner_id' => $this->user->id,
            'date_time' => now()->subDay(),
            'created_at' => now()->subDay(),
        ]);

        $result = $this->service->isEligible($this->user);

        expect($result->source)->not->toBe('trypass');
    })->group('smoke');

    it('passes for first game created within last 5 minutes (owner)', function () {
        Game::factory()->create([
            'owner_id' => $this->user->id,
            'date_time' => now()->addDays(30), // far future — not the 7-day check
            'created_at' => now()->subMinutes(2),
        ]);

        $result = $this->service->isEligible($this->user);

        expect($result->eligible)->toBeTrue()
            ->and($result->source)->toBe('trypass')
            ->and($result->reason)->toBe('trypass_first_game_created');
    })->group('smoke');

    it('passes for game joined (approved participant on recently created game) within 5 minutes', function () {
        $game = Game::factory()->create([
            'date_time' => now()->addDays(30),
            'created_at' => now()->subMinutes(2),
        ]);
        GameParticipant::factory()->create([
            'game_id' => $game->id,
            'user_id' => $this->user->id,
        ]);

        $result = $this->service->isEligible($this->user);

        expect($result->eligible)->toBeTrue()
            ->and($result->source)->toBe('trypass')
            ->and($result->reason)->toBe('trypass_game_joined');
    })->group('smoke');

    it('passes for game invitation received within last 5 minutes', function () {
        $host = User::factory()->create();
        $game = Game::factory()->create([
            'owner_id' => $host->id,
            'date_time' => now()->addDays(30),
            'created_at' => now()->subMinutes(2),
        ]);
        GameParticipant::factory()->create([
            'game_id' => $game->id,
            'user_id' => $this->user->id,
            'status' => ParticipantStatus::Pending->value,
        ]);

        $result = $this->service->isEligible($this->user);

        expect($result->eligible)->toBeTrue()
            ->and($result->source)->toBe('trypass')
            ->and($result->reason)->toBe('trypass_invitation_received');
    })->group('smoke');

    it('passes for first campaign created within last 5 minutes', function () {
        Campaign::factory()->create([
            'owner_id' => $this->user->id,
            'created_at' => now()->subMinutes(2),
        ]);

        $result = $this->service->isEligible($this->user);

        expect($result->eligible)->toBeTrue()
            ->and($result->source)->toBe('trypass')
            ->and($result->reason)->toBe('trypass_first_campaign_created');
    })->group('smoke');

    it('does not trypass for second campaign created within 5 minutes', function () {
        Campaign::factory()->create([
            'owner_id' => $this->user->id,
            'created_at' => now()->subDay(),
        ]);
        Campaign::factory()->create([
            'owner_id' => $this->user->id,
            'created_at' => now()->subMinutes(2),
        ]);

        $result = $this->service->isEligible($this->user);

        expect($result->reason)->not->toBe('trypass_first_campaign_created');
    })->group('smoke');

    it('trypass overrides even when score gate would fail', function () {
        // No visit days, no game participation, no social investment — score gate would fail
        // But a recently-created game with the user as pending participant triggers invitation trypass
        $host = User::factory()->create();
        $game = Game::factory()->create([
            'owner_id' => $host->id,
            'date_time' => now()->addDays(30),
            'created_at' => now()->subMinutes(2),
        ]);
        GameParticipant::factory()->create([
            'game_id' => $game->id,
            'user_id' => $this->user->id,
            'status' => ParticipantStatus::Pending->value,
        ]);

        $result = $this->service->isEligible($this->user);

        expect($result->eligible)->toBeTrue()
            ->and($result->source)->toBe('trypass');
    })->group('smoke');

    it('trypass is blocked when baseline fails', function () {
        $this->user->update(['profile_complete' => false]);

        $host = User::factory()->create();
        $game = Game::factory()->create([
            'owner_id' => $host->id,
            'date_time' => now()->addDays(30),
            'created_at' => now()->subMinutes(2),
        ]);
        GameParticipant::factory()->create([
            'game_id' => $game->id,
            'user_id' => $this->user->id,
            'status' => ParticipantStatus::Pending->value,
        ]);

        $result = $this->service->isEligible($this->user);

        expect($result->eligible)->toBeFalse()
            ->and($result->reason)->toBe('baseline_missing');
    })->group('smoke');
});

// ── Score Gate (boundary tests: 0, 1, 2 of 3 signals) ──

describe('Score gate combinations', function () {
    it('rejects with 0 of 3 signals', function () {
        $result = $this->service->isEligible($this->user);

        expect($result->eligible)->toBeFalse()
            ->and($result->reason)->toBe('score_too_low');
    })->group('smoke');

    it('rejects with only 1 of 3 signals (visits)', function () {
        UserAppVisit::factory()->create([
            'user_id' => $this->user->id,
            'visit_date' => now()->subDay()->toDateString(),
        ]);
        UserAppVisit::factory()->create([
            'user_id' => $this->user->id,
            'visit_date' => now()->toDateString(),
        ]);

        $result = $this->service->isEligible($this->user);

        expect($result->eligible)->toBeFalse()
            ->and($result->reason)->toBe('score_too_low');
    })->group('smoke');

    it('accepts with 2 of 3 signals (visits + games)', function () {
        UserAppVisit::factory()->create([
            'user_id' => $this->user->id,
            'visit_date' => now()->subDay()->toDateString(),
        ]);
        UserAppVisit::factory()->create([
            'user_id' => $this->user->id,
            'visit_date' => now()->toDateString(),
        ]);

        $game = Game::factory()->create([
            'date_time' => now()->subDay(),
            'created_at' => now()->subDay(),
        ]);
        GameParticipant::factory()->create([
            'game_id' => $game->id,
            'user_id' => $this->user->id,
            'created_at' => now()->subDay(),
        ]);

        $result = $this->service->isEligible($this->user);

        expect($result->eligible)->toBeTrue()
            ->and($result->source)->toBe('baseline+score')
            ->and($result->reason)->toBe('engagement_threshold_met');
    })->group('smoke');
});

// ── Baseline: a home area, not a legacy location row ──

describe('Baseline home area', function () {
    it('rejects a member without a home area even with every engagement signal', function () {
        $unplaced = User::factory()->create([
            'profile_complete' => true,
            'email_verified_at' => now(),
        ]);

        UserAppVisit::factory()->create([
            'user_id' => $unplaced->id,
            'visit_date' => now()->subDay()->toDateString(),
        ]);
        UserAppVisit::factory()->create([
            'user_id' => $unplaced->id,
            'visit_date' => now()->toDateString(),
        ]);

        GameParticipant::factory()->create([
            'game_id' => Game::factory()->create(['date_time' => now()->subDay()])->id,
            'user_id' => $unplaced->id,
            'created_at' => now()->subDay(),
        ]);

        $result = $this->service->isEligible($unplaced);

        expect($result->eligible)->toBeFalse()
            ->and($result->reason)->toBe('baseline_missing');
    });

    it('rejects a member whose hub was deleted, residual columns or not', function () {
        // An admin deleting a hub nulls home_city_id (ON DELETE SET NULL) and
        // leaves the other home columns behind: that member has no home area.
        $removed = City::factory()->canonical()->create();
        $orphaned = User::factory()->withHomeArea($removed)->create([
            'profile_complete' => true,
            'email_verified_at' => now(),
        ]);
        $removed->delete();
        $orphaned->refresh();

        expect($orphaned->home_precision)->not->toBeNull();

        $result = $this->service->isEligible($orphaned);

        expect($result->eligible)->toBeFalse()
            ->and($result->reason)->toBe('baseline_missing');
    });

    it('accepts a member on a hub that carries no centroid yet', function () {
        // Declaring a hub is declaring a home area, before the rebuild adopts
        // the legacy row and gives it a centroid.
        $legacy = City::factory()->create(['city' => 'Legacy Hub']);
        $member = User::factory()->withHomeArea($legacy)->create([
            'profile_complete' => true,
            'email_verified_at' => now(),
        ]);
        Game::factory()->create([
            'owner_id' => $member->id,
            'date_time' => now()->addDays(3),
        ]);

        $result = $this->service->isEligible($member);

        expect($result->eligible)->toBeTrue()
            ->and($result->reason)->toBe('trypass_game_upcoming');
    });
});

// ── Session Caching ────────────────────────────────────

describe('Session caching', function () {
    it('caches result in session with 1-hour TTL', function () {
        // Make user ineligible (no signals)
        $result = $this->service->isEligible($this->user);

        $cacheKey = "pwa_eligibility_{$this->user->id}";
        $cached = session($cacheKey);

        expect($cached)->not->toBeNull()
            ->and($cached['eligible'])->toBe($result->eligible)
            ->and($cached['reason'])->toBe($result->reason)
            ->and($cached['source'])->toBe($result->source)
            ->and($cached['expires'])->toBeGreaterThan(now()->timestamp);
    })->group('smoke');

    it('returns cached result on subsequent calls', function () {
        // First call — no signals → not eligible
        $result1 = $this->service->isEligible($this->user);
        expect($result1->eligible)->toBeFalse();

        // Add a qualifying signal
        $follower = User::factory()->create();
        UserRelationship::create([
            'user_id' => $follower->id,
            'related_user_id' => $this->user->id,
            'type' => RelationshipType::Follow,
        ]);

        // Second call — should return cached (not eligible) since cache hasn't expired
        $result2 = $this->service->isEligible($this->user);
        expect($result2->eligible)->toBeFalse()
            ->and($result2->reason)->toBe('score_too_low');
    })->group('smoke');

    it('reevaluate bypasses cache', function () {
        // First call — cached
        $this->service->isEligible($this->user);

        // Add a qualifying signal (game invitation)
        $host = User::factory()->create();
        $game = Game::factory()->create([
            'owner_id' => $host->id,
            'date_time' => now()->addDays(30),
            'created_at' => now()->subMinutes(2),
        ]);
        GameParticipant::factory()->create([
            'game_id' => $game->id,
            'user_id' => $this->user->id,
            'status' => ParticipantStatus::Pending->value,
        ]);

        // Reevaluate should detect the trypass
        $result = $this->service->reevaluate($this->user);
        expect($result->eligible)->toBeTrue()
            ->and($result->source)->toBe('trypass');
    })->group('smoke');

    it('expires cached result after TTL', function () {
        // First call
        $this->service->isEligible($this->user);

        // Manually expire the cache
        $cacheKey = "pwa_eligibility_{$this->user->id}";
        $cached = session($cacheKey);
        $cached['expires'] = now()->subMinute()->timestamp;
        session([$cacheKey => $cached]);

        // Add a qualifying signal (game invitation)
        $host = User::factory()->create();
        $game = Game::factory()->create([
            'owner_id' => $host->id,
            'date_time' => now()->addDays(30),
            'created_at' => now()->subMinutes(2),
        ]);
        GameParticipant::factory()->create([
            'game_id' => $game->id,
            'user_id' => $this->user->id,
            'status' => ParticipantStatus::Pending->value,
        ]);

        // Should re-evaluate (cache expired)
        $result = $this->service->isEligible($this->user);
        expect($result->eligible)->toBeTrue()
            ->and($result->source)->toBe('trypass');
    })->group('smoke');
});

// ── Edge Cases ─────────────────────────────────────────

describe('Edge cases', function () {
    it('does not trypass for pending participant on upcoming game', function () {
        $game = Game::factory()->create(['date_time' => now()->addDays(3)]);
        GameParticipant::factory()->create([
            'game_id' => $game->id,
            'user_id' => $this->user->id,
            'status' => ParticipantStatus::Pending->value,
        ]);

        $result = $this->service->isEligible($this->user);
        // Pending participant should not trigger trypass_game_upcoming
        expect($result->reason)->not->toBe('trypass_game_upcoming');
    })->group('smoke');

    it('trypass game_joined uses participant created_at, not game created_at', function () {
        // Create an OLD game (created days ago, date_time in the past so it's not "upcoming")
        $oldGame = Game::factory()->create([
            'owner_id' => User::factory()->create()->id,
            'created_at' => now()->subDays(7),
            'date_time' => now()->subDays(7),
        ]);

        // Participant was just approved (created_at = now, auto-set by model)
        GameParticipant::factory()->create([
            'user_id' => $this->user->id,
            'game_id' => $oldGame->id,
        ]);

        $result = $this->service->isEligible($this->user);

        // SHOULD trigger trypass_game_joined because the participant's created_at
        // is within the 5-minute window, even though the game itself is old
        expect($result->eligible)->toBeTrue();
        expect($result->reason)->toBe('trypass_game_joined');
    })->group('smoke');
});
