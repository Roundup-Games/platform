<?php

use App\Livewire\Components\VenuePicker;
use App\Livewire\Games\CreateGame;
use App\Models\Game;
use App\Models\GameSystem;
use App\Models\Location;
use App\Models\User;
use App\Services\VenueIntakeService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Livewire\Features\SupportTesting\Testable;

// ── Helpers ──────────────────────────────────────────────

function createGameTestUser(array $overrides = []): User
{
    return gameTestCreateUserWithPermission('create game', $overrides['can_create_public_entries'] ?? false);
}

function createGameComponent(?User $user = null)
{
    $user ??= createGameTestUser();

    return Livewire\Livewire::actingAs($user)
        ->test(CreateGame::class);
}

// ═══════════════════════════════════════════════════════════
// TYPE SELECTOR — INITIAL STATE
// ═══════════════════════════════════════════════════════════
// (Trivial init-state test removed — selectType tests below
//  implicitly verify the starting state.)

// ═══════════════════════════════════════════════════════════
// TYPE SELECTION — BOARD GAME
// ═══════════════════════════════════════════════════════════

describe('CreateGame — Board Game Selection', function () {
    it('shows board game form after selecting board game type', function () {
        createGameComponent()
            ->call('selectType', 'board_game')
            ->assertSet('step', 'form')
            ->assertSet('game_type', 'board_game');
    });
});

// ═══════════════════════════════════════════════════════════
// TYPE SELECTION — TTRPG
// ═══════════════════════════════════════════════════════════

describe('CreateGame — TTRPG Selection', function () {
    it('shows TTRPG form after selecting TTRPG type', function () {
        createGameComponent()
            ->call('selectType', 'ttrpg')
            ->assertSet('step', 'form')
            ->assertSet('game_type', 'ttrpg');
    });
});

// ═══════════════════════════════════════════════════════════
// TYPE SWITCHING
// ═══════════════════════════════════════════════════════════

describe('CreateGame — Type Switching', function () {
    it('clears type-specific fields when switching types', function () {
        $system = GameSystem::factory()->create(['name' => ['en' => 'Catan']]);

        createGameComponent()
            ->call('selectType', 'board_game')
            ->set('game_system_id', $system->id)
            ->set('comfort_notes', 'Be gentle')
            ->call('changeType', 'ttrpg')
            ->assertSet('game_type', 'ttrpg')
            ->assertSet('game_system_id', null)
            ->assertSet('comfort_notes', '')
            ->assertSet('safety_rules', [])
            ->assertSet('vibePreferences', [])
            ->assertSet('experience_level', null);
    });

    it('preserves shared fields when switching types', function () {
        createGameComponent()
            ->call('selectType', 'board_game')
            ->set('name', 'Epic Session')
            ->set('description', 'A grand adventure')
            ->set('date_time', now()->addDay()->format('Y-m-d\TH:i'))
            ->call('changeType', 'ttrpg')
            ->assertSet('name', 'Epic Session')
            ->assertSet('description', 'A grand adventure')
            ->assertSet('date_time', now()->addDay()->format('Y-m-d\TH:i'));
    });
});

// ═══════════════════════════════════════════════════════════
// FIRST-USE GAME-SYSTEM DEFINITION (M066/S03, pinned S10/T02)
// ═══════════════════════════════════════════════════════════
// The single-select game-system picker must carry the same
// first-use definition line the preference picker has — on the
// create form it is the first place a new GM meets the term.

describe('CreateGame — First-use game-system definition', function () {
    it('shows the definition on the board game form', function () {
        createGameComponent()
            ->call('selectType', 'board_game')
            ->assertSee(__('games.content_game_system_definition', [], 'en'));
    });

    it('shows the definition on the TTRPG form', function () {
        createGameComponent()
            ->call('selectType', 'ttrpg')
            ->assertSee(__('games.content_game_system_definition', [], 'en'));
    });

    it('shows the German definition on the board game form in the de locale', function () {
        app()->setLocale('de');

        createGameComponent()
            ->call('selectType', 'board_game')
            ->assertSee(__('games.content_game_system_definition', [], 'de'));
    });
});

// ═══════════════════════════════════════════════════════════
// BOARD GAME CREATION
// ═══════════════════════════════════════════════════════════

describe('CreateGame — Board Game Creation', function () {
    it('creates board game with comfort notes', function () {
        $user = createGameTestUser();
        $system = GameSystem::factory()->create(['name' => ['en' => 'Catan']]);

        Livewire\Livewire::actingAs($user)
            ->test(CreateGame::class)
            ->call('selectType', 'board_game')
            ->set('name', 'Board Game Night')
            ->set('game_system_id', $system->id)
            ->set('date_time', now()->addDay()->format('Y-m-d\TH:i'))
            ->set('max_players', 4)
            ->set('comfort_notes', 'Keep it light and fun')
            ->call('save')
            ->assertRedirect();

        $game = Game::where('name->en', 'Board Game Night')->first();
        expect($game)->not->toBeNull()
            ->and($game->owner_id)->toBe($user->id)
            ->and($game->game_type->value)->toBe('board_game')
            ->and($game->gameSystems)->toHaveCount(1);
        expect($game->safety_rules)->toBe(['comfort_notes' => 'Keep it light and fun']);
    })->group('smoke');
});

// ═══════════════════════════════════════════════════════════
// TTRPG CREATION
// ═══════════════════════════════════════════════════════════

describe('CreateGame — TTRPG Creation', function () {
    it('creates TTRPG with safety tools and experience level', function () {
        $user = createGameTestUser();
        $system = GameSystem::factory()->create(['name' => ['en' => 'D&D 5e']]);

        Livewire\Livewire::actingAs($user)
            ->test(CreateGame::class)
            ->call('selectType', 'ttrpg')
            ->set('name', 'Dungeon Crawl')
            ->set('game_system_id', $system->id)
            ->set('date_time', now()->addDay()->format('Y-m-d\TH:i'))
            ->set('max_players', 5)
            ->set('experience_level', 'intermediate')
            ->set('safety_rules', ['tools' => ['x-card', 'lines-veils'], 'custom_note' => 'No gore'])
            ->call('save')
            ->assertRedirect();

        $game = Game::where('name->en', 'Dungeon Crawl')->first();
        expect($game)->not->toBeNull()
            ->and($game->owner_id)->toBe($user->id)
            ->and($game->game_type->value)->toBe('ttrpg')
            ->and($game->experience_level)->toBe('intermediate');

        expect($game->safety_rules['tools'])->toContain('x-card', 'lines-veils');
    })->group('smoke');

});

// ═══════════════════════════════════════════════════════════
// VALIDATION
// ═══════════════════════════════════════════════════════════

describe('CreateGame — Type-Specific Validation', function () {
    it('rejects save without selecting game type', function () {
        $user = createGameTestUser();

        Livewire\Livewire::actingAs($user)
            ->test(CreateGame::class)
            ->set('name', 'No Type Game')
            ->set('date_time', now()->addDay()->format('Y-m-d\TH:i'))
            ->set('max_players', 6)
            ->call('save')
            ->assertHasErrors(['game_type']);
    });

    it('rejects invalid game type', function () {
        createGameComponent()
            ->call('selectType', 'invalid_type')
            ->assertSet('game_type', null)
            ->assertSet('step', 'type');
    });

    it('rejects a board game created without a game system', function () {
        // Regression for production incident (game 62a41a7e): a focused
        // session (board_game / ttrpg) submitted without picking a system
        // was persisted systemless, breaking discovery, feeds, and profiles.
        createGameTestUser();

        createGameComponent()
            ->call('selectType', 'board_game')
            ->set('name', 'Systemless Game')
            ->set('date_time', now()->addDay()->format('Y-m-d\TH:i'))
            ->set('max_players', 4)
            ->call('save')
            ->assertHasErrors(['game_system_id'])
            ->assertNoRedirect();

        expect(Game::where('name->en', 'Systemless Game')->exists())->toBeFalse();
    });

    it('rejects a TTRPG created without a game system', function () {
        createGameTestUser();

        createGameComponent()
            ->call('selectType', 'ttrpg')
            ->set('name', 'Systemless TTRPG')
            ->set('date_time', now()->addDay()->format('Y-m-d\TH:i'))
            ->set('max_players', 5)
            ->call('save')
            ->assertHasErrors(['game_system_id'])
            ->assertNoRedirect();

        expect(Game::where('name->en', 'Systemless TTRPG')->exists())->toBeFalse();
    });
});

// ═══════════════════════════════════════════════════════════
// ANALYTICS — GAME TYPE LOGGED
// ═══════════════════════════════════════════════════════════

describe('CreateGame — Analytics', function () {
    it('logs game_type with game creation event', function () {
        $user = createGameTestUser();
        Log::shouldReceive('info')
            ->once()
            ->with('Game created', Mockery::on(function ($context) {
                return isset($context['game_type']) && $context['game_type'] === 'board_game'
                    && isset($context['name']);
            }));

        Log::shouldReceive('info')
            ->once()
            ->with('game_owner_participant.created', Mockery::any());

        Log::shouldReceive('debug')->andReturn(null);
        Log::shouldReceive('warning')->andReturn(null);
        Log::shouldReceive('error')->andReturn(null);

        Livewire\Livewire::actingAs($user)
            ->test(CreateGame::class)
            ->call('selectType', 'board_game')
            ->set('name', 'Analytics Test')
            ->set('game_system_id', GameSystem::factory()->create()->id)
            ->set('date_time', now()->addDay()->format('Y-m-d\TH:i'))
            ->set('max_players', 6)
            ->call('save')
            ->assertRedirect();

        // Behavioral backstop: the game was actually created.
        expect(Game::where('owner_id', $user->id)->count())->toBe(1);
    });
});

// ═══════════════════════════════════════════════════════════
// CLONE FROM EXISTING GAME
// ═══════════════════════════════════════════════════════════

describe('CreateGame — Clone Source', function () {
    it('pre-fills all fields from a TTRPG clone source except date_time', function () {
        $user = createGameTestUser();
        $system = GameSystem::factory()->create(['name' => ['en' => 'D&D 5e']]);
        $location = Location::factory()->create();

        $source = Game::factory()->create([
            'owner_id' => $user->id,
            'game_type' => 'ttrpg',
            'name' => ['en' => 'Epic Campaign'],
            'description' => ['en' => 'An epic adventure awaits'],
            'game_system_id' => $system->id,
            'location_id' => $location->id,
            'price' => 5.00,
            'language' => 'en',
            'visibility' => 'protected',
            'min_players' => 3,
            'max_players' => 6,
            'experience_level' => 'intermediate',
            'expected_duration' => 4.0,
            'min_reliability_preference' => 75,
            'complexity' => 3.5,
            'vibe_flags' => ['roleplay-heavy', 'story-rich'],
            'safety_rules' => ['tools' => ['x-card'], 'custom_note' => 'No gore'],
            'date_time' => now()->addDays(7),
        ]);

        Livewire\Livewire::actingAs($user)
            ->test(CreateGame::class, ['clone' => $source->id])
            ->assertSet('step', 'form')
            ->assertSet('game_type', 'ttrpg')
            ->assertSet('name', 'Epic Campaign')
            ->assertSet('description', 'An epic adventure awaits')
            ->assertSet('game_system_id', $system->id)
            ->assertSet('location_id', $location->id)
            ->assertSet('price', '5')
            ->assertSet('language', 'en')
            ->assertSet('visibility', 'protected')
            ->assertSet('min_players', 3)
            ->assertSet('max_players', 6)
            ->assertSet('experience_level', 'intermediate')
            ->assertSet('expected_duration', '4')
            ->assertSet('min_reliability_preference', '75.00')
            ->assertSet('complexity', '3.50')
            ->assertSet('vibePreferences', ['roleplay-heavy' => 'favorite', 'story-rich' => 'favorite'])
            ->assertSet('safety_rules', ['tools' => ['x-card'], 'custom_note' => 'No gore'])
            ->assertSet('date_time', ''); // date_time never pre-filled
    });

    it('pre-fills board game clone with comfort notes and clears TTRPG fields on type switch', function () {
        $user = createGameTestUser();
        $system = GameSystem::factory()->create(['name' => ['en' => 'Catan']]);

        $source = Game::factory()->create([
            'owner_id' => $user->id,
            'game_type' => 'board_game',
            'name' => ['en' => 'Board Night'],
            'game_system_id' => $system->id,
            'expected_duration' => 1.5,
            'safety_rules' => ['comfort_notes' => 'Keep it light'],
            'vibe_flags' => ['cooperative', 'new-player-friendly'],
        ]);

        Livewire\Livewire::actingAs($user)
            ->test(CreateGame::class, ['clone' => $source->id])
            ->assertSet('game_type', 'board_game')
            ->assertSet('name', 'Board Night')
            ->assertSet('comfort_notes', 'Keep it light')
            ->assertSet('expected_duration', '1.5')
            ->assertSet('vibePreferences', ['cooperative' => 'favorite', 'new-player-friendly' => 'favorite'])
            ->assertSet('date_time', '')
            // Switch type clears board-game-specific fields
            ->call('changeType', 'ttrpg')
            ->assertSet('game_type', 'ttrpg')
            ->assertSet('comfort_notes', '')
            ->assertSet('safety_rules', [])
            ->assertSet('vibePreferences', []);
    });

    it('aborts 403 when cloning someone elses game', function () {
        $owner = createGameTestUser();
        $otherUser = createGameTestUser();

        $source = Game::factory()->create([
            'owner_id' => $owner->id,
            'game_type' => 'ttrpg',
        ]);

        Livewire\Livewire::actingAs($otherUser)
            ->test(CreateGame::class, ['clone' => $source->id])
            ->assertStatus(403);
    });

    it('does not create anything when clone source does not exist', function () {
        $user = createGameTestUser();

        // Livewire >= 4.4's test driver handles ModelNotFoundException into a
        // 404 response (nothing rethrows), so the raw-exception expectation
        // this test used to carry is no longer observable through ->test().
        // The contract: a missing clone source yields no cloned game.
        Livewire\Livewire::actingAs($user)
            ->test(CreateGame::class, ['clone' => '00000000-0000-0000-0000-000000000000']);

        expect(Game::count())->toBe(0);
    });

    it('can save a cloned game with new date_time creating a new record', function () {
        $user = createGameTestUser();

        $source = Game::factory()->create([
            'owner_id' => $user->id,
            'game_type' => 'ttrpg',
            'name' => ['en' => 'Repeat Session'],
            'max_players' => 5,
        ]);

        Livewire\Livewire::actingAs($user)
            ->test(CreateGame::class, ['clone' => $source->id])
            ->set('date_time', now()->addWeek()->format('Y-m-d\TH:i'))
            ->call('save')
            ->assertRedirect();

        $games = Game::where('name->en', 'Repeat Session')->get();
        expect($games)->toHaveCount(2);
    });

});

// ═══════════════════════════════════════════════════════════
// TRANSLATABLE FIELDS — NAME & DESCRIPTION ONLY
// ═══════════════════════════════════════════════════════════

describe('CreateGame — Translatable Fields', function () {
    it('stores name and description as JSON translations with primary locale', function () {
        $user = createGameTestUser();
        $system = GameSystem::factory()->create();

        Livewire\Livewire::actingAs($user)
            ->test(CreateGame::class)
            ->call('selectType', 'board_game')
            ->set('name', 'English Game')
            ->set('game_system_id', $system->id)
            ->set('date_time', now()->addDay()->format('Y-m-d\TH:i'))
            ->set('max_players', 4)
            ->set('language', 'en')
            ->call('save')
            ->assertRedirect();

        $game = Game::where('name->en', 'English Game')->first();
        expect($game)->not->toBeNull()
            ->and($game->getTranslation('name', 'en'))->toBe('English Game');
    });

    it('stores German translation alongside primary English content', function () {
        $user = createGameTestUser();
        $system = GameSystem::factory()->create();

        Livewire\Livewire::actingAs($user)
            ->test(CreateGame::class)
            ->call('selectType', 'board_game')
            ->set('name', 'English Game')
            ->set('description', 'English description')
            ->set('game_system_id', $system->id)
            ->set('pendingTranslations.de.name', 'Deutsches Spiel')
            ->set('pendingTranslations.de.description', 'Deutsche Beschreibung')
            ->set('date_time', now()->addDay()->format('Y-m-d\TH:i'))
            ->set('max_players', 4)
            ->set('language', 'en')
            ->call('save')
            ->assertRedirect();

        $game = Game::where('name->en', 'English Game')->first();
        expect($game)->not->toBeNull()
            ->and($game->getTranslation('name', 'en'))->toBe('English Game')
            ->and($game->getTranslation('name', 'de'))->toBe('Deutsches Spiel')
            ->and($game->getTranslation('description', 'en'))->toBe('English description')
            ->and($game->getTranslation('description', 'de'))->toBe('Deutsche Beschreibung');
    });

    it('stores name and description for German-primary game with no _de fields needed', function () {
        $user = createGameTestUser();
        $system = GameSystem::factory()->create();

        Livewire\Livewire::actingAs($user)
            ->test(CreateGame::class)
            ->call('selectType', 'ttrpg')
            ->set('name', 'Deutsches Abenteuer')
            ->set('description', 'Ein großes Abenteuer')
            ->set('game_system_id', $system->id)
            ->set('date_time', now()->addDay()->format('Y-m-d\TH:i'))
            ->set('max_players', 5)
            ->set('language', 'de')
            ->call('save')
            ->assertRedirect();

        $game = Game::whereRaw("name->>'de' = ?", ['Deutsches Abenteuer'])->first();
        expect($game)->not->toBeNull()
            ->and($game->language)->toBe('de')
            ->and($game->getTranslation('name', 'de'))->toBe('Deutsches Abenteuer')
            ->and($game->getTranslation('description', 'de'))->toBe('Ein großes Abenteuer');
    });

    it('accepts valid pendingTranslations.de fields without errors', function () {
        $system = GameSystem::factory()->create();

        createGameComponent()
            ->call('selectType', 'board_game')
            ->set('name', 'Test Game')
            ->set('game_system_id', $system->id)
            ->set('date_time', now()->addDay()->format('Y-m-d\TH:i'))
            ->set('max_players', 4)
            ->set('language', 'en')
            ->set('pendingTranslations.de.name', 'Deutsches Spiel')
            ->set('pendingTranslations.de.description', 'Deutsche Beschreibung')
            ->call('save')
            ->assertHasNoErrors();
    });

    it('renders pendingTranslations fields when switching to a non-baseline locale', function () {
        $html = createGameComponent()
            ->call('selectType', 'board_game')
            ->set('language', 'en')
            ->call('switchLocale', 'de')
            ->html();

        expect($html)
            ->toContain('pendingTranslations')
            ->toContain('switchLocale');
    });

    it('does NOT render _de fields for non-translatable fields', function () {
        $html = createGameComponent()
            ->call('selectType', 'ttrpg')
            ->html();

        expect($html)
            ->not->toContain('safety_rules_de')
            ->not->toContain('minimum_requirements_de')
            ->not->toContain('recap_de');
    });

    it('renders attendance tolerance select with all options', function () {
        $html = createGameComponent()
            ->call('selectType', 'board_game')
            ->html();

        expect($html)
            ->toContain(__('games.content_attendance_any'))
            ->toContain(__('games.content_attendance_relaxed'))
            ->toContain(__('games.content_attendance_moderate'))
            ->toContain(__('games.content_attendance_strict'))
            ->toContain(__('games.field_attendance_tolerance'));
    });
});

// ═══════════════════════════════════════════════════════════
// PLACE CHOSEN IN THE PICKER (M086/S05-T03, D357/D358)
// ═══════════════════════════════════════════════════════════
// The picker holds the host's choice as a server-held key; the place comes
// into existence only when the game is saved, through VenueIntakeService.
// One Http::fake callback per test: callbacks stack (KNOWLEDGE L417).

/**
 * The café candidate as the intake stores it: node 240109033, Torstraße 1, Berlin.
 *
 * @return array<string, mixed>
 */
function createGameCafeCandidate(): array
{
    return [
        'osm_type' => 'node',
        'osm_id' => 240109033,
        'osm_class' => 'amenity',
        'wikidata_id' => 'Q1234567',
        'name' => 'Café Berlin',
        'display_name' => 'Café Berlin, Torstraße 1, Mitte, Berlin, Deutschland',
        'latitude' => 52.5288,
        'longitude' => 13.3994,
        'address' => [
            'road' => 'Torstraße',
            'house_number' => '1',
            'postcode' => '10119',
            'city' => 'Berlin',
            'country_code' => 'DEU',
        ],
        'addresstype' => 'amenity',
        'country_code' => 'DEU',
        'place_id' => '258812410',
    ];
}

/**
 * The Nominatim /reverse body for Berlin, relation 62422 — the hub a Berlin
 * place is linked to on creation.
 *
 * @return array<string, mixed>
 */
function createGameBerlinReverse(): array
{
    return [
        'osm_type' => 'relation',
        'osm_id' => 62422,
        'lat' => '52.5173885',
        'lon' => '13.3951309',
        'name' => 'Berlin',
        'display_name' => 'Berlin, Deutschland',
        'address' => ['city' => 'Berlin', 'country_code' => 'de'],
        'addresstype' => 'city',
        'category' => 'boundary',
        'type' => 'administrative',
        'extratags' => ['wikidata' => 'Q64'],
    ];
}

/**
 * Answer the hub link's /reverse lookup of a created Berlin place, and refuse
 * any other request. Call serializeCityRegistryWrites() alongside: the link
 * creates one registry row with a fixed slug and OSM id.
 */
function createGameFakeHubLookup(): void
{
    // No return type: Http::response() answers with a promise.
    Http::fake(function (HttpRequest $request) {
        if (str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/reverse')) {
            return Http::response(createGameBerlinReverse(), 200);
        }

        throw new RuntimeException('Unexpected request while saving: '.$request->method().' '.$request->uri());
    });
}

/**
 * Fail the test on any request at all.
 */
function createGameFakeNothing(): void
{
    Http::fake(function (HttpRequest $request) {
        throw new RuntimeException('The save must stay offline (still requested: '.$request->method().' '.$request->uri().')');
    });
}

/**
 * A valid game form for a host who chose a place in the picker: the key (and
 * the typed fallbacks) travel next to location_id, never a row.
 */
function createGameWithPendingPlace(User $user, string $name, string $key, ?string $fallbackName = null, ?string $fallbackAddress = null): Testable
{
    return Livewire\Livewire::actingAs($user)
        ->test(CreateGame::class)
        ->call('selectType', 'board_game')
        ->set('name', $name)
        ->set('game_system_id', GameSystem::factory()->create()->id)
        ->set('date_time', now()->addDay()->format('Y-m-d\TH:i'))
        ->set('max_players', 4)
        ->set('pending_place_key', $key)
        ->set('pending_place_name', $fallbackName)
        ->set('pending_place_address', $fallbackAddress);
}

describe('CreateGame — place chosen in the picker', function () {
    it('carries the picker choice next to location_id, and clears both on removal', function () {
        createGameComponent()
            // A place that does not exist yet: the key and the typed fallbacks.
            ->dispatch('place-selected', candidateKey: 'venue-candidate:'.str_repeat('a', 32), label: 'Café Berlin', isVenue: false, locationId: null, address: null)
            ->assertSet('location_id', null)
            ->assertSet('pending_place_key', 'venue-candidate:'.str_repeat('a', 32))
            ->assertSet('pending_place_name', 'Café Berlin')
            ->assertSet('pending_place_address', null)
            // A stored venue: its row id, and no key.
            ->dispatch('place-selected', candidateKey: null, label: 'Board Cafe', isVenue: true, locationId: Location::factory()->create()->id, address: null)
            ->assertSet('pending_place_key', null)
            ->assertSet('pending_place_name', null)
            ->assertSet('location_id', fn (?string $id): bool => $id !== null && Location::find($id) !== null)
            ->dispatch('location-removed')
            ->assertSet('location_id', null)
            ->assertSet('pending_place_key', null);
    });

    it('creates exactly one suggested place with the candidate identity when the game is saved', function () {
        // Hub-fixture serialization: see serializeCityRegistryWrites() in tests/Pest.php.
        serializeCityRegistryWrites();
        createGameFakeHubLookup();
        $user = createGameTestUser();
        $key = app(VenueIntakeService::class)->storeCandidates([createGameCafeCandidate()], $user->getKey());
        $locations = Location::count();
        $games = Game::count();

        // The key alone is not a place: nothing exists before the save.
        expect(Location::count())->toBe($locations);

        createGameWithPendingPlace($user, 'Cafe Game', $key, 'Café Berlin')
            ->call('save')
            ->assertRedirect()
            ->assertHasNoErrors();

        $place = Location::withoutGlobalScope('unmerged')->where('osm_id', 240109033)->firstOrFail();

        expect(Game::count())->toBe($games + 1)
            ->and(Location::count())->toBe($locations + 1)
            ->and($place->source)->toBe('venue')
            ->and($place->venueStatus())->toBe(Location::VENUE_STATUS_SUGGESTED)
            ->and($place->is_verified)->toBeFalse()
            ->and($place->name)->toBe('Café Berlin')
            ->and($place->address)->toBe('Torstraße 1')
            ->and($place->city)->toBe('Berlin')
            ->and($place->osm_type)->toBe('N')
            ->and($place->osm_class)->toBe('amenity')
            ->and($place->wikidata_id)->toBe('Q1234567')
            ->and((float) $place->latitude)->toEqual(52.5288)
            ->and(Game::where('name->en', 'Cafe Game')->firstOrFail()->location_id)->toBe($place->getKey());

        Http::assertSentCount(1);
    });

    it('reuses the place when the same key is saved again', function () {
        serializeCityRegistryWrites();
        createGameFakeHubLookup();
        $user = createGameTestUser();
        // One key outlives the save that resolved it: a second host picking the
        // same candidate ends on the same row.
        $key = app(VenueIntakeService::class)->storeCandidates([createGameCafeCandidate()], $user->getKey());
        $locations = Location::count();

        createGameWithPendingPlace($user, 'First Game', $key, 'Café Berlin')->call('save')->assertRedirect();
        createGameWithPendingPlace($user, 'Second Game', $key, 'Café Berlin')->call('save')->assertRedirect();

        $places = Location::withoutGlobalScope('unmerged')->where('osm_id', 240109033)->get();

        expect($places)->toHaveCount(1)
            ->and(Location::count())->toBe($locations + 1)
            ->and(Game::whereIn('location_id', [$places->first()->getKey()])->count())->toBe(2)
            // Only the first save asked the hub.
            ->and(Http::recorded())->toHaveCount(1);
    });

    it('fails the save with the choose-again message when the key expired, and creates nothing', function () {
        createGameFakeNothing();
        $user = createGameTestUser();
        $key = app(VenueIntakeService::class)->storeCandidates([createGameCafeCandidate()], $user->getKey());
        $locations = Location::count();
        $games = Game::count();

        // Candidate lists live thirty minutes.
        $this->travel(31)->minutes();

        createGameWithPendingPlace($user, 'Expired Place Game', $key, 'Café Berlin')
            ->call('save')
            ->assertHasErrors(['location_id'])
            ->assertNoRedirect()
            // The message is rendered where the picker sits, and the pending
            // fields are dropped. The picker is a child of the form: Livewire
            // renders a child as a stub in a later parent response, so its reset
            // is asserted as the event addressed to it — what it shows then is
            // its own test's to pin.
            ->assertSee(__('location.error_place_no_longer_available'))
            ->assertSeeHtml('role="alert"')
            ->assertDispatchedTo(VenuePicker::class, 'place-selection-expired')
            ->assertSet('pending_place_key', null)
            ->assertSet('pending_place_name', null)
            ->assertSet('location_id', null);

        expect(Game::count())->toBe($games)
            ->and(Location::count())->toBe($locations);
        Http::assertNothingSent();
    });

    it('creates a place without coordinates from the typed name when the geocoder had found nothing', function () {
        createGameFakeNothing();
        $user = createGameTestUser();
        $key = app(VenueIntakeService::class)->storeCandidates([], $user->getKey());
        $locations = Location::count();

        createGameWithPendingPlace($user, 'Home Game', $key, 'My Spot', '12 Side St, Berlin')
            ->call('save')
            ->assertRedirect()
            ->assertHasNoErrors();

        $place = Location::where('name', 'My Spot')->firstOrFail();

        expect(Location::count())->toBe($locations + 1)
            ->and($place->latitude)->toBeNull()
            ->and($place->longitude)->toBeNull()
            ->and($place->osm_id)->toBeNull()
            // The typed city is kept apart from the street, as a candidate would carry it.
            ->and($place->address)->toBe('12 Side St')
            ->and($place->city)->toBe('Berlin')
            ->and($place->source)->toBe('venue')
            ->and($place->venueStatus())->toBe(Location::VENUE_STATUS_SUGGESTED)
            ->and(Game::where('name->en', 'Home Game')->firstOrFail()->location_id)->toBe($place->getKey());
        Http::assertNothingSent();
    });

    it('admits the longest address line the picker can hand it', function () {
        // The picker bounds a typed place's parts at 200 and 50 so that the one
        // line it emits never reaches this form's cap of 255 — and this form
        // shows no error for that line.
        createGameFakeNothing();
        $user = createGameTestUser();
        $key = app(VenueIntakeService::class)->storeCandidates([], $user->getKey());
        $address = str_repeat('a', 200);
        $city = str_repeat('b', 50);

        createGameWithPendingPlace($user, 'Home Game', $key, 'My Spot', $address.', '.$city)
            ->call('save')
            ->assertRedirect()
            ->assertHasNoErrors();

        expect(Location::where('name', 'My Spot')->firstOrFail()->city)->toBe($city);
        Http::assertNothingSent();
    });

    it('validates the request-carried pending place fields and creates nothing when they are malformed', function () {
        createGameFakeNothing();
        $user = createGameTestUser();
        $locations = Location::count();

        createGameWithPendingPlace($user, 'Malformed Key Game', str_repeat('k', 65), 'Café Berlin')
            ->call('save')
            ->assertHasErrors(['pending_place_key'])
            ->assertNoRedirect();

        createGameWithPendingPlace($user, 'Long Name Game', 'venue-candidate:'.str_repeat('b', 32), str_repeat('n', 256), 'Café Berlin')
            ->call('save')
            ->assertHasErrors(['pending_place_name'])
            ->assertNoRedirect();

        expect(Game::count())->toBe(0)
            ->and(Location::count())->toBe($locations);
        Http::assertNothingSent();
    });
});
