<?php

use App\Console\Dev\DemoSeedCommand;
use App\Enums\ParticipantRole;
use App\Models\BadgeEvent;
use App\Models\BadgeUser;
use App\Models\Campaign;
use App\Models\Game;
use App\Models\GameParticipant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Helpers\ChildProcessDatabase;

/*
|--------------------------------------------------------------------------
| DemoSeedCommand / DemoTeardownCommand
|--------------------------------------------------------------------------
|
| demo:seed is a single-file bulk seeder (10k users, venues and hubs,
| memberships, games, campaigns, events, teams, social graph, notifications)
| registered ONLY outside production (AppServiceProvider::boot).
| These tests run it at toy scale to prove the invariants that break
| silently when a model or schema changes, since nothing else in CI
| executes it:
|
|  - seeding produces marker-flagged demo data across the major models,
|  - re-seeding without teardown is refused (idempotency guard),
|  - demo:teardown removes every demo row and side effect,
|  - the memory limit is raised only where PHP's is too low for the default
|    scale, and the default scale fits in what it is raised to.
|
| Since M069/S05/T5 the seeder also carries the deterministic badge-cohort
| fixtures (attendance resolution stamps, old-table tenures, Discord guild
| links, closed-quarter events, first-session reviewers), so these tests
| additionally pin those surfaces and their teardown.
*/

describe('run in this process', function () {
    beforeEach(function () {
        // The seed writes fixed registry keys (three hubs with fixed slugs and
        // OSM ids, their cells) and the badge sweep writes fixed badge
        // definitions: both locks, in the order tests/Pest.php defines them, so
        // parallel workers cannot deadlock on either unique index.
        serializeBadgeDefinitionWrites();
        serializeCityRegistryWrites();

        // Provision the game systems the seeder resolves by slug (its own public
        // constants are the contract). Without them the seeder fails fast with a
        // clear error — which is correct behavior, just not what these tests
        // exercise.
        seedDemoGameSystems();
    });

    it('seeds marker-flagged demo data across the major models', function () {
        // Full mode (no --cohort-only): the ONLY test that pays for the noise
        // blocks (social graph, scheduled sessions, campaigns, short links) —
        // keeping every insert path exercised in CI exactly once per run
        // (the policy from the 2026-11-01 harness report).
        $this->artisan('demo:seed', [
            '--users' => '25',
            '--gms' => '3',
            '--subscribers' => '1',
        ])->assertSuccessful();
        $demoUsers = User::where('email', 'like', '%@example.org')
            ->where('bio', 'like', '%[TEST]%')
            ->get();

        expect($demoUsers)->not->toBeEmpty();
        expect(Game::whereIn('owner_id', $demoUsers->pluck('id'))->count())->toBeGreaterThan(0);
        expect(Campaign::whereIn('owner_id', $demoUsers->pluck('id'))->count())->toBeGreaterThan(0);

        // Games carry a normalized location (post location-normalization steady
        // state) and an approved owner participant — two invariants most likely
        // to break when the schema evolves.
        $demoGame = Game::whereIn('owner_id', $demoUsers->pluck('id'))->first();
        expect($demoGame->location_id)->not->toBeNull();

        expect(GameParticipant::where('game_id', $demoGame->id)
            ->where('role', ParticipantRole::Owner->value)
            ->where('status', 'approved')
            ->exists())->toBeTrue();

        // Badge-cohort fixture surfaces (M069/S05/T5): completed sessions carry
        // organizer-resolved attendance at scale, and the deterministic Discord /
        // event blocks exist.
        expect(Game::whereNotNull('attendance_resolved_at')->count())->toBeGreaterThan(0);
        expect(DB::table('discord_guilds')->whereIn('owner_user_id', $demoUsers->pluck('id'))->count())->toBe(2);
        expect(DB::table('discord_guild_organizers')->whereIn('user_id', $demoUsers->pluck('id'))->count())->toBe(3);

        // The short links carry ids this seeder wrote by hand: the sequence must
        // sit past them, or the next real short link on the same database
        // collides with a demo row.
        $sequence = (object) DB::selectOne('select last_value, is_called from short_links_id_seq');
        expect((int) $sequence->last_value)->toBeGreaterThanOrEqual((int) DB::table('short_links')->max('id'));

        // Events: the eight badge-cohort fixtures plus the four catalogued
        // events (DemoSeedCommand::EVENTS — a convention and three smaller
        // days, each with tables, registrations and an announcement). Full mode
        // only, and created at every scale: an event borrows an organizer from
        // another hub when its city has none.
        expect(DB::table('events')->whereIn('organizer_id', $demoUsers->pluck('id'))->count())->toBe(12);
    });

    it('refuses to seed twice without a teardown (idempotency guard)', function () {
        // The guard keys on marker users (@example.org + [TEST] bio) — a
        // --cohort-only seed produces them exactly like a full seed, so the
        // expensive noise blocks need not run twice for this assertion (the
        // default full invocation below still proves the guard fires for the
        // command's canonical form).
        $this->artisan('demo:seed', [
            '--users' => '25',
            '--gms' => '3',
            '--subscribers' => '1',
            '--cohort-only' => true,
        ])->assertSuccessful();

        $this->artisan('demo:seed', [
            '--users' => '25',
            '--gms' => '3',
            '--subscribers' => '1',
        ])->assertExitCode(1);
    });

    it('tears down every demo row and side effect', function () {
        // --cohort-only suffices here: every cascade surface asserted below
        // (games, participants, events + announcements + registrations,
        // discord guilds/organizers, badge holds) is created by the badge
        // fixtures or the completed sessions — the noise blocks add none of
        // the asserted rows. Full-scale coverage stays in the first test.
        $this->artisan('demo:seed', [
            '--users' => '25',
            '--gms' => '3',
            '--subscribers' => '1',
            '--cohort-only' => true,
        ])->assertSuccessful();

        $demoUserIds = User::where('email', 'like', '%@example.org')->pluck('id');
        $demoGameIds = Game::whereIn('owner_id', $demoUserIds)->pluck('id');
        $demoEventIds = DB::table('events')->whereIn('organizer_id', $demoUserIds)->pluck('id');

        // Badge holds ride the demo users through the sweep first, so the
        // FK-cascade claim is exercised against real badge_user/badge_events
        // rows instead of an empty table.
        $this->artisan('badges:sync')->assertSuccessful();
        $this->artisan('badges:sweep')->assertSuccessful();
        expect(BadgeUser::whereIn('user_id', $demoUserIds)->count())->toBeGreaterThan(0);

        $this->artisan('demo:teardown', ['--force' => true])->assertSuccessful();

        expect(User::whereIn('id', $demoUserIds)->count())->toBe(0);
        expect(Game::whereIn('id', $demoGameIds)->count())->toBe(0);
        expect(GameParticipant::whereIn('game_id', $demoGameIds)->count())->toBe(0);
        expect(User::where('email', 'like', '%@example.org')->count())->toBe(0);

        // Badge-cohort fixture surfaces (M069/S05/T5)
        expect(DB::table('events')->whereIn('id', $demoEventIds)->count())->toBe(0);
        expect(DB::table('event_announcements')->whereIn('event_id', $demoEventIds)->count())->toBe(0);
        expect(DB::table('event_registrations')->whereIn('event_id', $demoEventIds)->count())->toBe(0);
        expect(DB::table('discord_guilds')->whereIn('owner_user_id', $demoUserIds)->count())->toBe(0);
        expect(DB::table('discord_guild_organizers')->whereIn('user_id', $demoUserIds)->count())->toBe(0);

        // badge_user cascades on user delete; badge_events cascade with the
        // badge_user rows they audit (migration 2026_10_17_110000).
        expect(BadgeUser::whereIn('user_id', $demoUserIds)->count())->toBe(0);
        expect(BadgeEvent::whereHas('badgeUser', fn ($query) => $query->whereIn('user_id', $demoUserIds))->count())->toBe(0);
    });
});

it('raises the memory limit only when PHP gave it less than the seed needs', function (string $given, ?string $raiseTo) {
    expect(DemoSeedCommand::memoryLimitToRaise($given))->toBe($raiseTo);
})->with([
    'PHP\'s default' => ['128M', '512M'],
    'a bare byte count' => ['134217728', '512M'],
    'just under' => ['511M', '512M'],
    'exactly what it needs' => ['512M', null],
    'more than it needs' => ['2G', null],
    'no limit' => ['-1', null],
    'not a size' => ['banana', null],
]);

it('seeds at its default scale under PHP\'s default memory limit', function () {
    // The decision above, in a process of its own: a test worker is never
    // given a lower limit than it already uses. The child cannot see this
    // test's transaction, so it gets a database of its own holding the game
    // systems it needs. Nothing is committed into the database the parallel
    // workers share, where a row is every worker's for as long as it exists:
    // held there for the length of this child's run, the catalogue's systems
    // failed three tests on other workers (2026-12-08, nightly 48080342257).
    // A dry run writes nothing.
    $database = ChildProcessDatabase::create('seeder-child');

    try {
        seedDemoGameSystems('seeder-child');

        $command = $database->environment().' '.sprintf(
            '%s -d memory_limit=128M %s demo:seed --dry-run --no-interaction 2>&1',
            escapeshellarg((string) PHP_BINARY),
            escapeshellarg((string) realpath(base_path('artisan'))),
        );

        exec($command, $output, $exit);
        $output = implode("\n", $output);

        expect($exit)->toBe(0, $output)
            ->and($output)->toContain('Memory limit raised from 128M to 512M for this run')
            ->and($output)->toContain('DRY RUN')
            ->and($output)->toContain('10,000')
            ->and((int) sharedDatabaseSession()->query("SELECT COUNT(*) FROM game_systems WHERE slug IN ('gloomhaven', 'catan')")->fetchColumn())->toBe(0);
    } finally {
        $database->drop();
    }
});
