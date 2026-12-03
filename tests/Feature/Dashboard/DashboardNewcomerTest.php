<?php

use App\Enums\GameStatus;
use App\Enums\ParticipantStatus;
use App\Livewire\Dashboard;
use App\Models\City;
use App\Models\Game;
use App\Models\GameParticipant;
use App\Models\GameSystem;
use App\Models\Location;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    Cache::flush();
    Log::spy();
    URL::defaults(['locale' => 'en']);
});

// ── Newcomer dashboard renders for eligible users ────────────────

describe('Newcomer dashboard rendering', function () {
    test('dashboard renders newcomer template for eligible user', function () {
        $user = User::factory()->create(['created_at' => now()->subDays(5)]);
        $this->actingAs($user);

        $component = Livewire::test(Dashboard::class);

        $mode = $component->viewData('dashboard')->mode;
        expect($mode)->toBe('newcomer');

        // Verify the typed view-model carries the newcomer wing
        $component->assertViewHas('dashboard');
        expect($component->viewData('dashboard')->newcomer)->not->toBeNull();
    });

    test('dashboard does not render newcomer data for established user', function () {
        $user = User::factory()->create(['created_at' => now()->subDays(60)]);
        $this->actingAs($user);

        $component = Livewire::test(Dashboard::class);

        $mode = $component->viewData('dashboard')->mode;
        expect($mode)->toBe('established');

        // Established users get no newcomer wing (no stub data)
        expect($component->viewData('dashboard')->newcomer)->toBeNull();
    });
});

// ── Welcome card shows personalized data ─────────────────────────

describe('Welcome card personalization', function () {
    test('welcome card shows user first name and city', function () {
        // The member's home area (D351): the Hamburg hub
        $hub = City::factory()->canonical([
            'city' => 'Hamburg',
            'latitude' => 53.55,
            'longitude' => 10.0,
        ])->create();

        $user = User::factory()->withHomeArea($hub)->create([
            'name' => 'Anna Schmidt',
            'created_at' => now()->subDays(3),
        ]);
        $this->actingAs($user);

        $component = Livewire::test(Dashboard::class);

        $welcome = $component->viewData('dashboard')->newcomer->newcomerWelcome;
        expect($welcome['first_name'])->toBe('Anna');
        expect($welcome['city'])->toBe('Hamburg');
        expect($welcome['has_location'])->toBeTrue();
    });

    test('welcome card shows preferred systems', function () {
        $system = GameSystem::create(['name' => 'D&D 5e', 'slug' => 'dnd-5e-welcome-'.Str::random(8)]);
        $user = User::factory()->create(['created_at' => now()->subDays(2)]);
        $user->gameSystemPreferences()->attach($system->id, ['preference_type' => 'favorite']);

        $this->actingAs($user);
        $component = Livewire::test(Dashboard::class);

        $welcome = $component->viewData('dashboard')->newcomer->newcomerWelcome;
        expect($welcome['preferred_systems'])->toContain('D&D 5e');

        $user->gameSystemPreferences()->detach();
    });

    test('welcome card shows matching games count when location set', function () {
        $location = Location::create([
            'name' => 'Match Count City',
            'city' => 'Berlin',
            'latitude' => 52.52,
            'longitude' => 13.405,
        ]);

        // The member's home area (D351): a hub whose centroid is where the game is
        $hub = City::factory()->canonical(['latitude' => 52.52, 'longitude' => 13.405])->create();

        $system = GameSystem::create(['name' => 'Welcome System', 'slug' => 'welcome-sys-'.Str::random(8)]);
        $user = User::factory()->withHomeArea($hub)->create([
            'created_at' => now()->subDays(2),
        ]);
        $user->gameSystemPreferences()->attach($system->id, ['preference_type' => 'favorite']);

        $owner = User::factory()->create();

        // Create a matching scheduled game nearby
        Game::create([
            'id' => (string) Str::uuid(),
            'owner_id' => $owner->id,
            'game_system_id' => $system->id,
            'name' => 'Welcome Matching Game',
            'description' => 'Test game',
            'expected_duration' => 2.0,
            'language' => 'en',
            'location' => ['address' => 'Berlin', 'lat' => 52.52, 'lng' => 13.405],
            'status' => GameStatus::Scheduled->value,
            'date_time' => now()->addDays(3),
            'max_players' => 6,
            'location_id' => $location->id,
            'visibility' => 'public',
        ]);

        $this->actingAs($user);
        $component = Livewire::test(Dashboard::class);

        $welcome = $component->viewData('dashboard')->newcomer->newcomerWelcome;
        expect($welcome['matching_games_count'])->toBeGreaterThanOrEqual(1);

        $user->gameSystemPreferences()->detach();
    });

    test('welcome card has correct message key based on data', function () {
        // User without location, without preferences → basic message
        $user = User::factory()->create(['created_at' => now()->subDay()]);
        $this->actingAs($user);

        $component = Livewire::test(Dashboard::class);
        $welcome = $component->viewData('dashboard')->newcomer->newcomerWelcome;
        expect($welcome['welcome_message_key'])->toBe('welcome_basic');
    });

    test('welcome card with no location returns has_location false', function () {
        $user = User::factory()->create(['created_at' => now()->subDay()]);
        $this->actingAs($user);

        $component = Livewire::test(Dashboard::class);
        $welcome = $component->viewData('dashboard')->newcomer->newcomerWelcome;
        expect($welcome['has_location'])->toBeFalse();
    });
});

// ── Preference matches display with relevance badges ─────────────

describe('Preference matches with relevance badges', function () {
    test('preference matches show games with correct structure', function () {
        $location = Location::create([
            'name' => 'Badge City',
            'city' => 'Badge City',
            'latitude' => 50.5,
            'longitude' => 9.5,
        ]);

        // The member's home area (D351): a hub whose centroid is where the game is
        $hub = City::factory()->canonical(['latitude' => 50.5, 'longitude' => 9.5])->create();

        $system = GameSystem::create(['name' => 'Badge System', 'slug' => 'badge-sys-'.Str::random(8)]);
        $user = User::factory()->withHomeArea($hub)->create([
            'created_at' => now()->subDays(2),
        ]);
        $user->gameSystemPreferences()->attach($system->id, ['preference_type' => 'favorite']);

        $owner = User::factory()->create();

        $game = Game::create([
            'id' => (string) Str::uuid(),
            'owner_id' => $owner->id,
            'game_system_id' => $system->id,
            'name' => 'Badge Test Game',
            'description' => 'Badge test',
            'expected_duration' => 3.0,
            'language' => 'en',
            'location' => ['address' => 'Badge City', 'lat' => 50.5, 'lng' => 9.5],
            'status' => GameStatus::Scheduled->value,
            'date_time' => now()->addDays(4),
            'max_players' => 6,
            'location_id' => $location->id,
            'visibility' => 'public',
        ]);

        $this->actingAs($user);
        $component = Livewire::test(Dashboard::class);

        $matches = $component->viewData('dashboard')->newcomer->preferenceMatches;
        expect($matches)->toHaveKeys(['games', 'total_nearby', 'preference_match_rate']);

        expect($matches['games'])->not->toBeEmpty('Seeded game should appear in preference matches');
        $gameResult = $matches['games'][0];
        expect($gameResult)->toHaveKeys([
            'id', 'name', 'date_time', 'expected_duration',
            'game_system_name', 'max_players', 'participant_count',
            'spots_available', 'distance_km', 'relevance_tags', 'score',
        ]);

        $user->gameSystemPreferences()->detach();
    });

    test('preference matches display matches_your_taste badge for preferred system', function () {
        $location = Location::create([
            'name' => 'Taste City',
            'city' => 'Taste City',
            'latitude' => 51.5,
            'longitude' => 8.5,
        ]);

        // The member's home area (D351): a hub whose centroid is where the games are
        $hub = City::factory()->canonical(['latitude' => 51.5, 'longitude' => 8.5])->create();

        $preferredSystem = GameSystem::create(['name' => 'Taste System', 'slug' => 'taste-sys-'.Str::random(8)]);
        $otherSystem = GameSystem::create(['name' => 'Other Taste System', 'slug' => 'other-taste-sys-'.Str::random(8)]);

        $user = User::factory()->withHomeArea($hub)->create([
            'created_at' => now()->subDays(2),
        ]);
        $user->gameSystemPreferences()->attach($preferredSystem->id, ['preference_type' => 'favorite']);

        $owner = User::factory()->create();

        $preferredGame = Game::create([
            'id' => (string) Str::uuid(),
            'owner_id' => $owner->id,
            'game_system_id' => $preferredSystem->id,
            'name' => 'Taste Match Game',
            'description' => 'Taste test',
            'expected_duration' => 2.5,
            'language' => 'en',
            'location' => ['address' => 'Taste City', 'lat' => 51.5, 'lng' => 8.5],
            'status' => GameStatus::Scheduled->value,
            'date_time' => now()->addDays(5),
            'max_players' => 6,
            'location_id' => $location->id,
            'visibility' => 'public',
        ]);

        $otherGame = Game::create([
            'id' => (string) Str::uuid(),
            'owner_id' => $owner->id,
            'game_system_id' => $otherSystem->id,
            'name' => 'No Taste Match Game',
            'description' => 'Other test',
            'expected_duration' => 2.5,
            'language' => 'en',
            'location' => ['address' => 'Taste City', 'lat' => 51.5, 'lng' => 8.5],
            'status' => GameStatus::Scheduled->value,
            'date_time' => now()->addDays(5),
            'max_players' => 6,
            'location_id' => $location->id,
            'visibility' => 'public',
        ]);

        $this->actingAs($user);
        $component = Livewire::test(Dashboard::class);

        $matches = $component->viewData('dashboard')->newcomer->preferenceMatches;

        $preferredEntry = collect($matches['games'])->first(fn ($g) => $g['id'] === $preferredGame->id);
        $otherEntry = collect($matches['games'])->first(fn ($g) => $g['id'] === $otherGame->id);

        expect($preferredEntry)->not->toBeNull('Preferred game should appear in matches');
        expect($preferredEntry['relevance_tags']['matches_your_taste'])->toBeTrue();

        if ($otherEntry) {
            expect($otherEntry['relevance_tags']['matches_your_taste'])->toBeFalse();
        }

        $user->gameSystemPreferences()->detach();
    });

    test('preference matches empty when user has no location', function () {
        $user = User::factory()->create(['created_at' => now()->subDays(2)]);
        $this->actingAs($user);

        $component = Livewire::test(Dashboard::class);
        $matches = $component->viewData('dashboard')->newcomer->preferenceMatches;

        expect($matches['games'])->toBe([]);
        expect($matches['total_nearby'])->toBe(0);
    });
});

// ── Progress tracker shows correct steps ─────────────────────────

describe('Progress tracker steps', function () {
    test('progress tracker shows 4 steps with correct names', function () {
        $user = User::factory()->create(['created_at' => now()->subDays(2)]);
        $this->actingAs($user);

        $component = Livewire::test(Dashboard::class);
        $tracker = $component->viewData('dashboard')->newcomer->progressTracker;

        expect($tracker)->toHaveKeys(['steps', 'current_step', 'completion_percentage']);
        expect($tracker['steps'])->toHaveCount(4);
    });

    test('progress tracker marks profile complete for profile_complete user', function () {
        $user = User::factory()->create([
            'created_at' => now()->subDays(2),
            'profile_complete' => true,
        ]);
        $this->actingAs($user);

        $component = Livewire::test(Dashboard::class);
        $tracker = $component->viewData('dashboard')->newcomer->progressTracker;

        expect($tracker['steps'][0]['is_complete'])->toBeTrue();
        expect($tracker['completion_percentage'])->toBeGreaterThanOrEqual(25);
    });

    test('progress tracker marks find-game complete when user has participation', function () {
        $user = User::factory()->create([
            'created_at' => now()->subDays(2),
            'profile_complete' => true,
        ]);

        $system = GameSystem::create(['name' => 'Progress System', 'slug' => 'progress-sys-'.Str::random(8)]);
        $user->gameSystemPreferences()->attach($system->id, ['preference_type' => 'favorite']);

        $owner = User::factory()->create();
        $game = Game::create([
            'id' => (string) Str::uuid(),
            'owner_id' => $owner->id,
            'game_system_id' => $system->id,
            'name' => 'Progress Game',
            'description' => 'Progress test',
            'expected_duration' => 2.0,
            'language' => 'en',
            'location' => ['address' => 'Progress City', 'lat' => 50.0, 'lng' => 10.0],
            'status' => GameStatus::Scheduled->value,
            'date_time' => now()->addDays(1),
            'max_players' => 5,
            'visibility' => 'public',
        ]);

        GameParticipant::factory()->create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'status' => ParticipantStatus::Pending->value,
        ]);

        $this->actingAs($user);
        $component = Livewire::test(Dashboard::class);
        $tracker = $component->viewData('dashboard')->newcomer->progressTracker;

        // Step 3 (Find Game) should be complete
        expect($tracker['steps'][2]['is_complete'])->toBeTrue();

        $user->gameSystemPreferences()->detach();
    });

    test('progress tracker starts at 0% for brand new user', function () {
        $user = User::factory()->create([
            'created_at' => now(),
            'profile_complete' => false,
        ]);
        $this->actingAs($user);

        $component = Livewire::test(Dashboard::class);
        $tracker = $component->viewData('dashboard')->newcomer->progressTracker;

        expect($tracker['completion_percentage'])->toBe(0);
        expect($tracker['current_step'])->toBe(1);
    });
});

// ── Nearby people section renders compatible users ───────────────

describe('Nearby people rendering', function () {
    test('nearby people returns empty for user without location', function () {
        $user = User::factory()->create(['created_at' => now()->subDays(2)]);
        $this->actingAs($user);

        $component = Livewire::test(Dashboard::class);
        $people = $component->viewData('dashboard')->newcomer->nearbyPeople;

        expect($people['people'])->toBe([]);
        expect($people['total_nearby'])->toBe(0);
    });

    test('nearby people shows compatible users with shared systems', function () {
        // Both members' home area (D351): the People City hub
        $hub = City::factory()->canonical([
            'city' => 'People City',
            'latitude' => 52.0,
            'longitude' => 13.0,
        ])->create();

        $system = GameSystem::create(['name' => 'People System', 'slug' => 'people-sys-'.Str::random(8)]);

        $user = User::factory()->withHomeArea($hub)->create([
            'created_at' => now()->subDays(3),
        ]);
        $user->gameSystemPreferences()->attach($system->id, ['preference_type' => 'favorite']);

        $nearbyUser = User::factory()->withHomeArea($hub)->create([
            'profile_complete' => true,
        ]);
        $nearbyUser->gameSystemPreferences()->attach($system->id, ['preference_type' => 'favorite']);

        $this->actingAs($user);
        $component = Livewire::test(Dashboard::class);

        $people = $component->viewData('dashboard')->newcomer->nearbyPeople;

        expect($people['people'])->not->toBeEmpty('Seeded nearby user should appear in results');
        $found = collect($people['people'])->first(fn ($p) => $p['id'] === $nearbyUser->id);
        expect($found)->not->toBeNull('Seeded nearby user should be in results');
        expect($found['shared_systems_count'])->toBeGreaterThanOrEqual(1);
        expect($found)->toHaveKeys(['id', 'name', 'avatar_url', 'top_system_name', 'shared_systems_count']);

        $user->gameSystemPreferences()->detach();
        $nearbyUser->gameSystemPreferences()->detach();
    });

    test('nearby people excludes self from results', function () {
        // The member's home area (D351): a hub at the old fixture's point
        $hub = City::factory()->canonical(['latitude' => 48.0, 'longitude' => 11.0])->create();

        $user = User::factory()->withHomeArea($hub)->create([
            'created_at' => now()->subDays(2),
            'profile_complete' => true,
        ]);

        $this->actingAs($user);
        $component = Livewire::test(Dashboard::class);

        $people = $component->viewData('dashboard')->newcomer->nearbyPeople;
        $selfInResults = collect($people['people'])->contains(fn ($p) => $p['id'] === $user->id);
        expect($selfInResults)->toBeFalse();
    });
});

// ── Sections with no data are absent from HTML ───────────────────

describe('Empty section rendering', function () {
    test('newcomer without location has empty matches and people sections', function () {
        $user = User::factory()->create(['created_at' => now()->subDay()]);
        $this->actingAs($user);

        $component = Livewire::test(Dashboard::class);

        $matches = $component->viewData('dashboard')->newcomer->preferenceMatches;
        $people = $component->viewData('dashboard')->newcomer->nearbyPeople;

        expect($matches['games'])->toBe([]);
        expect($matches['total_nearby'])->toBe(0);
        expect($people['people'])->toBe([]);
        expect($people['total_nearby'])->toBe(0);
    });

    test('welcome data always present for newcomer even without location', function () {
        $user = User::factory()->create([
            'name' => 'Fresh User',
            'created_at' => now()->subDay(),
        ]);
        $this->actingAs($user);

        $component = Livewire::test(Dashboard::class);

        $welcome = $component->viewData('dashboard')->newcomer->newcomerWelcome;
        expect($welcome)->not->toBe([]);
        expect($welcome)->toHaveKeys(['first_name', 'city', 'preferred_systems', 'has_location', 'welcome_message_key']);
        expect($welcome['first_name'])->toBe('Fresh');
        expect($welcome['has_location'])->toBeFalse();
    });

    test('progress tracker always present for newcomer', function () {
        $user = User::factory()->create(['created_at' => now()->subDay()]);
        $this->actingAs($user);

        $component = Livewire::test(Dashboard::class);

        $tracker = $component->viewData('dashboard')->newcomer->progressTracker;
        expect($tracker)->not->toBe([]);
        expect($tracker)->toHaveKeys(['steps', 'current_step', 'completion_percentage']);
        expect($tracker['steps'])->toHaveCount(4);
    });
});
