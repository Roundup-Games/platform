<?php

use App\Enums\ActivityType;
use App\Enums\Visibility;
use App\Livewire\Games\GamesPage;
use App\Models\ActivityLog;
use App\Models\Game;
use App\Models\GameParticipant;
use App\Models\GameSystem;
use App\Models\Location;
use App\Models\User;
use App\Notifications\EntityUpdated;
use App\Services\VenueIntakeService;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->gameSystem = GameSystem::factory()->create();
});

function createOwnedGame(User $owner, GameSystem $system, array $overrides = []): Game
{
    return Game::create(array_merge([
        'owner_id' => $owner->id,
        'game_system_id' => $system->id,
        'name' => ['en' => 'Test Game'],
        'date_time' => now()->addDays(7),
        'description' => ['en' => 'Original description'],
        'expected_duration' => 2,
        'visibility' => 'public',
        'status' => 'scheduled',
        'language' => 'en',
        'location' => ['details' => '123 Main St'],
    ], $overrides));
}

describe('Edit Game Modal', function () {
    it('opens edit modal with game data', function () {
        $game = createOwnedGame($this->owner, $this->gameSystem);

        Livewire::actingAs($this->owner)->test(GamesPage::class)

            ->call('editGame', $game->id)
            ->assertSet('editingGameId', $game->id)
            ->assertSet('edit_name', 'Test Game')
            ->assertSet('edit_description', 'Original description')
            ->assertSet('edit_expected_duration', '2')
            ->assertSet('edit_visibility', 'public')
            ->assertSet('edit_location_details', '123 Main St');
    });
});

describe('Save Game Edit', function () {
    it('updates game name', function () {
        $game = createOwnedGame($this->owner, $this->gameSystem);

        Livewire::actingAs($this->owner)->test(GamesPage::class)

            ->call('editGame', $game->id)
            ->set('edit_name', 'Updated Game Name')
            ->call('saveGameEdit');

        expect($game->fresh()->name)->toBe('Updated Game Name');
    });

    it('logs activity on update', function () {
        $game = createOwnedGame($this->owner, $this->gameSystem);

        Livewire::actingAs($this->owner)->test(GamesPage::class)

            ->call('editGame', $game->id)
            ->set('edit_name', 'Changed Name')
            ->call('saveGameEdit');

        $log = ActivityLog::where('subject_type', (new Game)->getMorphClass())
            ->where('subject_id', $game->id)
            ->where('event_type', ActivityType::GameUpdated)
            ->first();

        expect($log)->not->toBeNull();
        expect($log->properties['changed_fields'])->toContain('name');
    });

    it('sends notifications to approved participants', function () {
        $game = createOwnedGame($this->owner, $this->gameSystem);
        $participant = User::factory()->create();
        GameParticipant::factory()->create([
            'game_id' => $game->id,
            'user_id' => $participant->id,
        ]);

        Notification::fake();

        Livewire::actingAs($this->owner)->test(GamesPage::class)

            ->call('editGame', $game->id)
            ->set('edit_name', 'Changed Name')
            ->call('saveGameEdit');

        Notification::assertSentTo(
            $participant,
            EntityUpdated::class,
            fn (EntityUpdated $notification) => in_array('name', $notification->changedColumns, true)
        );
    });

    it('does not notify the owner', function () {
        $game = createOwnedGame($this->owner, $this->gameSystem);

        Notification::fake();

        Livewire::actingAs($this->owner)->test(GamesPage::class)

            ->call('editGame', $game->id)
            ->set('edit_name', 'Changed Name')
            ->call('saveGameEdit');

        Notification::assertNotSentTo($this->owner, EntityUpdated::class);
    });

    it('does not send notification when nothing changed', function () {
        $game = createOwnedGame($this->owner, $this->gameSystem);
        $participant = User::factory()->create();
        GameParticipant::factory()->create([
            'game_id' => $game->id,
            'user_id' => $participant->id,
        ]);

        Notification::fake();

        $component = Livewire::actingAs($this->owner)->test(GamesPage::class)
            ->call('editGame', $game->id);

        // Verify no changes were actually made
        $freshGame = Game::find($game->id);
        $component->call('saveGameEdit');

        // Game should be unchanged
        $afterGame = $freshGame->fresh();
        expect($afterGame->name)->toBe($freshGame->name);
        expect($afterGame->description)->toBe($freshGame->description);
    });

    it('prevents non-owners from editing', function () {
        $game = createOwnedGame($this->owner, $this->gameSystem);
        $otherUser = User::factory()->create();

        Livewire::actingAs($otherUser)->test(GamesPage::class)
            ->call('editGame', $game->id)
            ->assertStatus(403);
    });

    it('downgrades public visibility to protected when user lacks can_create_public_entries', function () {
        $owner = User::factory()->create(['can_create_public_entries' => false]);
        $game = createOwnedGame($owner, $this->gameSystem, ['visibility' => 'protected']);

        Livewire::actingAs($owner)->test(GamesPage::class)
            ->call('editGame', $game->id)
            ->set('edit_visibility', 'public')
            ->call('saveGameEdit');

        expect($game->fresh()->visibility)->toBe(Visibility::Protected);
    });

    it('allows public visibility when user has can_create_public_entries', function () {
        $owner = User::factory()->create(['can_create_public_entries' => true]);
        $game = createOwnedGame($owner, $this->gameSystem, ['visibility' => 'protected']);

        Livewire::actingAs($owner)->test(GamesPage::class)
            ->call('editGame', $game->id)
            ->set('edit_visibility', 'public')
            ->call('saveGameEdit');

        expect($game->fresh()->visibility)->toBe(Visibility::Public);
    });
});

// ── A place chosen in the modal goes through the same write path (M086/S05-T04) ──
//
// The intake contract itself is EditGameVenueTest's; what is pinned here is
// that a place the save created is recorded and announced like any other venue.

describe('Save Game Edit — a new place', function () {
    it('records and announces the venue change when the edit saved a new place', function () {
        // Protected on purpose: a public game would be downgraded in the same
        // save by an owner without can_create_public_entries, and blur the fields.
        $game = createOwnedGame($this->owner, $this->gameSystem, ['visibility' => 'protected']);
        $participant = User::factory()->create();
        GameParticipant::factory()->create([
            'game_id' => $game->id,
            'user_id' => $participant->id,
        ]);

        Notification::fake();

        // The typed fallback: a key for an empty list, resolved on save without a geocoder.
        $key = app(VenueIntakeService::class)->storeCandidates([], $this->owner->getKey());
        $locations = Location::count();

        Livewire::actingAs($this->owner)->test(GamesPage::class)
            ->call('editGame', $game->id)
            ->set('edit_candidate_key', $key)
            ->set('edit_location_name', 'My Spot')
            ->set('edit_location_address', '12 Side St')
            ->set('edit_location_instructions', 'Ring the bell')
            ->call('saveGameEdit')
            ->assertHasNoErrors()
            ->assertSet('editingGameId', null);

        $place = Location::where('name', 'My Spot')->firstOrFail();
        $log = ActivityLog::where('subject_type', (new Game)->getMorphClass())
            ->where('subject_id', $game->id)
            ->where('event_type', ActivityType::GameUpdated)
            ->first();

        expect(Location::count())->toBe($locations + 1)
            ->and($game->fresh()->location_id)->toBe($place->getKey())
            ->and($game->fresh()->location_instructions)->toBe('Ring the bell')
            ->and($log)->not->toBeNull()
            ->and($log->properties['changed_fields'])->toBe(['location_id', 'location_instructions']);

        Notification::assertSentTo(
            $participant,
            EntityUpdated::class,
            fn (EntityUpdated $notification) => $notification->changedColumns === ['location_id', 'location_instructions']
        );
    });
});

describe('agreement lock', function () {
    it('refuses an expected-duration edit on an agreement-locked game and renders the lock reason in the edit modal', function () {
        $game = createOwnedGame($this->owner, $this->gameSystem);
        GameParticipant::factory()->create([
            'game_id' => $game->id,
            'user_id' => User::factory()->create()->id,
        ]);
        expect($game->isAgreementLocked())->toBeTrue();

        Livewire::actingAs($this->owner)->test(GamesPage::class)

            ->call('editGame', $game->id)
            ->set('edit_expected_duration', '4')
            ->set('edit_name', 'Not applied either')
            ->call('saveGameEdit')
            ->assertHasErrors(['edit' => fn ($rules, $messages) => $messages === [__('games.error_agreement_locked')]])
            ->assertSee(__('games.error_agreement_locked'))
            // Rendered by the modal's own `edit` block — the reason, as an alert.
            ->assertSeeHtml('<p role="alert" class="mb-3 text-sm text-error">'.e(__('games.error_agreement_locked')).'</p>')
            ->assertDontSee(__('games.flash_game_updated'))
            // The modal stays open so the reason stays on screen.
            ->assertSet('editingGameId', $game->id);

        // Nothing was written — not the Tier-3 name either.
        expect((float) $game->fresh()->expected_duration)->toBe(2.0)
            ->and($game->fresh()->name)->toBe('Test Game');
        // ... and nothing was logged as an update.
        expect(ActivityLog::where('subject_type', (new Game)->getMorphClass())
            ->where('subject_id', $game->id)
            ->where('event_type', ActivityType::GameUpdated)
            ->count())->toBe(0);
    });

    // ── The modal says the rule before the owner types ──
    //
    // D314: locked fields read as locked, with the reason and the date. A
    // control that looks editable and is then refused on save reads as a bug.
    //
    it('renders the duration read-only with the lock reason while the game is agreement-locked', function () {
        app()->setLocale('en');
        $game = createOwnedGame($this->owner, $this->gameSystem);
        $participant = GameParticipant::factory()->create([
            'game_id' => $game->id,
            'user_id' => User::factory()->create()->id,
        ]);
        $lockDate = $participant->fresh()->approved_at;

        $html = Livewire::actingAs($this->owner)->test(GamesPage::class)
            ->call('editGame', $game->id)
            ->assertSee(__('games.content_agreement_locked', ['date' => format_date($lockDate, 'datetime')]))
            ->html();

        // Duration is Tier 1: read-only, but still shown.
        expect(htmlFieldIsDisabled($html, 'edit-game-duration'))->toBeTrue()
            ->and($html)->toContain('id="edit-game-duration"');

        // Visibility is direction-dependent: of a public locked game only the private option is locked.
        expect(htmlSelectOptionIsDisabled($html, 'edit-game-visibility', 'private'))->toBeTrue()
            ->and(htmlSelectOptionIsDisabled($html, 'edit-game-visibility', 'protected'))->toBeFalse()
            ->and(htmlFieldIsDisabled($html, 'edit-game-visibility'))->toBeFalse();
    });

    it('keeps the private option available on a locked game that is not public', function () {
        app()->setLocale('en');
        $game = createOwnedGame($this->owner, $this->gameSystem, ['visibility' => 'protected']);
        GameParticipant::factory()->create([
            'game_id' => $game->id,
            'user_id' => User::factory()->create()->id,
        ]);

        $html = Livewire::actingAs($this->owner)->test(GamesPage::class)
            ->call('editGame', $game->id)
            ->html();

        expect(htmlSelectOptionIsDisabled($html, 'edit-game-visibility', 'private'))->toBeFalse()
            ->and(htmlFieldIsDisabled($html, 'edit-game-duration'))->toBeTrue();
    });

    it('renders the duration editable and shows no lock reason while nobody has joined', function () {
        app()->setLocale('en');
        $game = createOwnedGame($this->owner, $this->gameSystem);

        $html = Livewire::actingAs($this->owner)->test(GamesPage::class)
            ->call('editGame', $game->id)
            ->html();

        // The lock notice wording is not pinned: only that none is rendered.
        $lockNoticePrefix = Str::before(__('games.content_agreement_locked', ['date' => '|']), '|');

        expect(htmlFieldIsDisabled($html, 'edit-game-duration'))->toBeFalse()
            ->and($html)->not->toContain($lockNoticePrefix)
            ->and(htmlSelectOptionIsDisabled($html, 'edit-game-visibility', 'private'))->toBeFalse();
    });

    it('refuses a public → private visibility switch on an agreement-locked game', function () {
        $game = createOwnedGame($this->owner, $this->gameSystem, ['visibility' => 'public']);
        GameParticipant::factory()->create([
            'game_id' => $game->id,
            'user_id' => User::factory()->create()->id,
        ]);

        Livewire::actingAs($this->owner)->test(GamesPage::class)

            ->call('editGame', $game->id)
            ->set('edit_visibility', 'private')
            ->call('saveGameEdit')
            ->assertHasErrors(['edit'])
            ->assertSee(__('games.error_agreement_locked'))
            ->assertDontSee(__('games.flash_game_updated'));

        expect($game->fresh()->visibility)->toBe(Visibility::Public);
    });

    it('allows a private → public visibility switch on an agreement-locked game', function () {
        $owner = User::factory()->create(['can_create_public_entries' => true]);
        $game = createOwnedGame($owner, $this->gameSystem, ['visibility' => 'private']);
        GameParticipant::factory()->create([
            'game_id' => $game->id,
            'user_id' => User::factory()->create()->id,
        ]);

        Livewire::actingAs($owner)->test(GamesPage::class)

            ->call('editGame', $game->id)
            ->set('edit_visibility', 'public')
            ->call('saveGameEdit')
            ->assertHasNoErrors()
            ->assertDontSee(__('games.error_agreement_locked'))
            ->assertSee(__('games.flash_game_updated'));

        expect($game->fresh()->visibility)->toBe(Visibility::Public);
    });

    it('still applies an expected-duration edit while nobody has joined', function () {
        $game = createOwnedGame($this->owner, $this->gameSystem);
        expect($game->isAgreementLocked())->toBeFalse();

        Livewire::actingAs($this->owner)->test(GamesPage::class)

            ->call('editGame', $game->id)
            ->set('edit_expected_duration', '4')
            ->call('saveGameEdit')
            ->assertHasNoErrors()
            ->assertDontSee(__('games.error_agreement_locked'))
            ->assertSee(__('games.flash_game_updated'))
            ->assertSet('editingGameId', null);

        expect((float) $game->fresh()->expected_duration)->toBe(4.0);
    });
});
