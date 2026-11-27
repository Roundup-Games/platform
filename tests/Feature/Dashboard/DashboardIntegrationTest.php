<?php

use App\Enums\AttendanceStatus;
use App\Enums\GameStatus;
use App\Enums\ParticipantStatus;
use App\Jobs\WarmDashboardCache;
use App\Livewire\Dashboard;
use App\Models\Game;
use App\Models\GameParticipant;
use App\Models\GameSystem;
use App\Models\Location;
use App\Models\User;
use App\Models\UserRelationship;
use App\Services\DashboardCacheService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    // Default to Thursday so the empty_week smart prompt (Priority 4, fires
    // Mon-Wed when the week is empty) cannot shadow the prompts under test.
    // setHour(12): the anchor must pin the hour too — smart-prompt type
    // selection is time-of-day sensitive, and carrying the real wall-clock
    // hour failed the suite when run around midnight (2026-11-02).
    $this->travelTo(community_now()->startOfWeek()->addDays(3)->setHour(12)); // Thursday midday

    $this->user = User::factory()->create();
    $this->actingAs($this->user);
    Cache::flush();
    Log::spy();
    URL::defaults(['locale' => 'en']);
});

// Helper: create an established user (approved participant of a completed game they didn't own).
function makeEstablishedParticipant(): User
{
    $user = User::factory()->create(['profile_complete' => true]);
    $host = User::factory()->create(['profile_complete' => true]);
    $system = GameSystem::factory()->create();

    $game = Game::factory()->create([
        'owner_id' => $host->id,
        'game_system_id' => $system->id,
        'status' => GameStatus::Completed->value,
        'date_time' => now()->subDays(10),
    ]);

    GameParticipant::factory()->attended()->create([
        'game_id' => $game->id,
        'user_id' => $user->id,
        'status' => ParticipantStatus::Approved->value,
    ]);

    return $user;
}

// ── Dashboard renders with all sections ─────────────────────────

describe('Dashboard rendering', function () {
    test('dashboard renders for authenticated user with all 6 sections', function () {
        $gameSystem = GameSystem::factory()->create();

        // Give the user a game so the week section has data
        Game::factory()->create([
            'owner_id' => $this->user->id,
            'game_system_id' => $gameSystem->id,
            'status' => 'scheduled',
            'date_time' => now()->addDay(),
        ]);

        $component = Livewire::test(Dashboard::class);

        // Verify the typed view-model carries all wired sections
        $component->assertViewHas('dashboard');
        $dashboard = $component->viewData('dashboard');
        expect($dashboard->shared->smartPrompt)->toBeArray()
            ->and($dashboard->shared->weekData)->toBeArray()
            ->and($dashboard->shared->contributions)->toBeArray()
            // Exactly one wing is active for the resolved mode.
            ->and($dashboard->newcomer)->not->toBeNull()
            ->and($dashboard->established)->toBeNull();

        // Verify dashboardMode is always resolvable
        expect($dashboard->mode)->toBeIn(['newcomer', 'established']);
    })->group('smoke');
});

// ── Dashboard mode resolution ───────────────────────────────────

describe('Dashboard mode', function () {
    test('new user gets newcomer mode', function () {
        // Fresh user — created just now, zero attended games
        $component = Livewire::test(Dashboard::class);

        $mode = $component->viewData('dashboard')->mode;
        expect($mode)->toBe('newcomer');
    });

    test('user with attended game gets established mode', function () {
        $game = Game::factory()->create([
            'owner_id' => $this->user->id,
            'status' => 'completed',
        ]);
        GameParticipant::factory()->create([
            'game_id' => $game->id,
            'user_id' => $this->user->id,
            'status' => ParticipantStatus::Approved,
            'attendance_status' => AttendanceStatus::Attended,
        ]);

        $component = Livewire::test(Dashboard::class);

        $mode = $component->viewData('dashboard')->mode;
        expect($mode)->toBe('established');
    });

    test('user older than 30 days gets established mode regardless of attendance', function () {
        // User created 31 days ago — no attended games but account is old
        $oldUser = User::factory()->create(['created_at' => now()->subDays(31)]);
        $this->actingAs($oldUser);
        URL::defaults(['locale' => 'en']);

        $component = Livewire::test(Dashboard::class);

        $mode = $component->viewData('dashboard')->mode;
        expect($mode)->toBe('established');
    });
});

// ── Cache lifecycle ─────────────────────────────────────────────

describe('Cache lifecycle', function () {
    test('cold cache: first visit computes synchronously and dispatches warm job', function () {
        Queue::fake();

        // Cold cache — no cache entries exist
        $component = Livewire::test(Dashboard::class);

        // Week data should be computed synchronously
        $weekData = $component->viewData('dashboard')->shared->weekData;
        expect($weekData)->not->toBeNull();
        expect($weekData)->toHaveKey('days');
        expect($weekData)->toHaveKey('summary');

        // Contributions should be computed synchronously
        $contributions = $component->viewData('dashboard')->shared->contributions;
        expect($contributions)->toHaveKey('hosted');
        expect($contributions)->toHaveKey('played');

        // WarmDashboardCache should have been dispatched (multiple section misses)
        Queue::assertPushed(WarmDashboardCache::class);
    });

    test('warm cache: second visit reads from cache without recomputation', function () {
        Queue::fake();

        // Cold visit — populate cache and count the queries it issues.
        DB::enableQueryLog();
        Livewire::test(Dashboard::class);
        $coldQueryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Verify cache was populated
        $weekKey = community_now()->startOfWeek()->format('Y-m-d');
        $cacheKey = "dashboard:week:{$this->user->id}:{$weekKey}";
        expect(Cache::get($cacheKey))->not->toBeNull();

        // Warm visit — weekData must be served from cache, so this visit issues
        // strictly fewer queries than the cold one. This is the actual contract
        // the test name promises; the previous version enabled the query log
        // but never asserted on it.
        //
        // DB::getQueryLog() accumulates across enable/disable cycles, so we
        // flush between measurements to isolate the warm-visit query set.
        DB::flushQueryLog();
        DB::enableQueryLog();
        $component = Livewire::test(Dashboard::class);
        $warmQueryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        expect($warmQueryCount)->toBeLessThan($coldQueryCount);

        // And the cached weekData is still returned intact.
        $weekData = $component->viewData('dashboard')->shared->weekData;
        expect($weekData)->toHaveKey('days');
    });
});

// ── Cache invalidation on game creation ─────────────────────────

describe('Cache invalidation', function () {
    test('cache invalidation on game creation clears week data for owner', function () {
        $cacheService = app(DashboardCacheService::class);
        $weekKey = community_now()->startOfWeek()->format('Y-m-d');

        // Pre-populate week cache using the service (correct key format)
        $cacheService->getWeekData($this->user);
        $cacheKey = "dashboard:week:{$this->user->id}:{$weekKey}";
        expect(Cache::get($cacheKey))->not->toBeNull();

        // Create a game — triggers saved hook → invalidateForGameEvent
        Game::factory()->create([
            'owner_id' => $this->user->id,
            'status' => GameStatus::Scheduled,
        ]);

        // Week cache should be cleared for owner
        expect(Cache::get($cacheKey))->toBeNull();
    });

    test('cache invalidation on follow clears feed for both users', function () {
        $target = User::factory()->create();

        // Pre-populate feed cache for both users using the service
        $cacheService = app(DashboardCacheService::class);
        $cacheService->getFeedData($this->user);
        $cacheService->getFeedData($target);

        $userFeedKey = "dashboard:feed:{$this->user->id}";
        $targetFeedKey = "dashboard:feed:{$target->id}";
        expect(Cache::get($userFeedKey))->not->toBeNull();
        expect(Cache::get($targetFeedKey))->not->toBeNull();

        // Follow — triggers invalidation for both users
        UserRelationship::follow($this->user, $target);

        // Both feeds should be cleared
        expect(Cache::get($userFeedKey))->toBeNull();
        expect(Cache::get($targetFeedKey))->toBeNull();
    });
});

// ── Smart Prompt integration ────────────────────────────────────

describe('Smart Prompt', function () {
    test('shows invitation nudge when invitations exist', function () {
        // Create a game and invite the user
        $inviter = User::factory()->create(['name' => 'Inviter']);
        $game = Game::factory()->create([
            'owner_id' => $inviter->id,
            'status' => 'scheduled',
            'date_time' => now()->addDay(),
        ]);
        GameParticipant::factory()->create([
            'game_id' => $game->id,
            'user_id' => $this->user->id,
            'status' => ParticipantStatus::Pending,
        ]);

        $component = Livewire::test(Dashboard::class);
        $smartPrompt = $component->viewData('dashboard')->shared->smartPrompt;

        expect($smartPrompt['type'])->toBe('pending_invitations');
    });

    test('shows upcoming session for tomorrow game', function () {
        $game = Game::factory()->create([
            'owner_id' => $this->user->id,
            'status' => 'scheduled',
            'date_time' => now()->addHours(12),
        ]);

        $component = Livewire::test(Dashboard::class);
        $smartPrompt = $component->viewData('dashboard')->shared->smartPrompt;

        expect($smartPrompt['type'])->toBe('upcoming_session');
    });
});

// ── Empty states ────────────────────────────────────────────────

describe('Empty states', function () {
    test('empty dashboard for new user: shows fallback prompt, no errors', function () {
        // Brand new user — no games, no follows, no location
        $component = Livewire::test(Dashboard::class);

        // Should render without errors
        $component->assertStatus(200);

        $smartPrompt = $component->viewData('dashboard')->shared->smartPrompt;
        expect($smartPrompt)->not->toBeNull();
        // New user should get either fallback_active or fallback_new
        expect($smartPrompt['type'])->toBeIn(['fallback_active', 'fallback_new']);

        // Week data should have 7 days with no games
        $weekData = $component->viewData('dashboard')->shared->weekData;
        expect($weekData['summary']['total'])->toBe(0);

        // Brand-new user resolves to newcomer: established wing is null (no stub data).
        $dashboard = $component->viewData('dashboard');
        expect($dashboard->newcomer)->not->toBeNull()
            ->and($dashboard->established)->toBeNull();
    });

    test('all sections have graceful empty states when data is missing', function () {
        // Established user with no location and no follows — established sections
        // render but are empty (opportunities/feed/trending have nothing to show).
        $this->actingAs(makeEstablishedParticipant());
        $component = Livewire::test(Dashboard::class);

        // Opportunities should be empty array (no location)
        $opportunities = $component->viewData('dashboard')->established->opportunities;
        expect($opportunities)->toHaveKey('games');
        expect($opportunities)->toHaveKey('total_available');

        // Contributions structure is present (the user attended one game to become established)
        $contributions = $component->viewData('dashboard')->shared->contributions;
        expect($contributions)->toHaveKeys(['hosted', 'played', 'recaps_written', 'reviews_given']);

        // Quick actions should always have at least one action
        $quickActions = $component->viewData('dashboard')->established->establishedQuickActions;
        expect($quickActions)->not->toBeEmpty();

        // No trending when no location
        $hasTrending = $component->viewData('dashboard')->established->communityFeed->showTrending;
        expect($hasTrending)->toBeFalse();
    });
});

// ── Recaps cache ────────────────────────────────────────────────

describe('Recaps cache', function () {
    test('recaps are served from cache on warm hit', function () {
        $user = makeEstablishedParticipant();
        $this->actingAs($user);
        $cacheService = app(DashboardCacheService::class);

        // Pre-warm the recaps cache
        $cacheService->warmRecaps($user);

        $cacheKey = "dashboard:recaps:{$user->id}";
        expect(Cache::get($cacheKey))->not->toBeNull();

        // Dashboard render should read from cache
        $component = Livewire::test(Dashboard::class);
        $newRecaps = $component->viewData('dashboard')->established->newRecaps;

        // Cache key must still be populated (not cleared by render)
        expect(Cache::get($cacheKey))->not->toBeNull();
        // newRecaps is a collection of stdClass objects
        expect($newRecaps)->toBeInstanceOf(Collection::class);
    });

    test('recaps cache is invalidated for user', function () {
        $cacheService = app(DashboardCacheService::class);

        $cacheService->warmRecaps($this->user);
        $cacheKey = "dashboard:recaps:{$this->user->id}";
        expect(Cache::get($cacheKey))->not->toBeNull();

        $cacheService->invalidateForUser((string) $this->user->id, ['recaps']);

        expect(Cache::get($cacheKey))->toBeNull();
    });
});
