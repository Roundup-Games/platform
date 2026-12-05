<?php

use App\Enums\VenueType;
use App\Livewire\Games\GamesPage;
use App\Models\Game;
use App\Models\GameParticipant;
use App\Models\GameSystem;
use App\Models\Location;
use App\Models\User;
use App\Notifications\EntityUpdated;
use App\Services\VenueIntakeService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    // The geocoder memoises every search: each test starts with an empty cache
    // (the array store) so its search reaches the fake.
    Cache::flush();
    $this->owner = User::factory()->create();
    $this->gameSystem = GameSystem::factory()->create();
});

function createGameWithVenue(User $owner, GameSystem $system, array $overrides = []): Game
{
    return Game::create(array_merge([
        'owner_id' => $owner->id,
        'game_system_id' => $system->id,
        'name' => ['en' => 'Test Game'],
        'date_time' => now()->addDays(7),
        'description' => ['en' => 'Original description'],
        'expected_duration' => 2,
        'visibility' => 'protected',
        'status' => 'scheduled',
        'language' => 'en',
        'location' => ['details' => '123 Main St'],
    ], $overrides));
}

function createGameWithLocation(User $owner, GameSystem $system, ?Location $location = null): Game
{
    return createGameWithVenue($owner, $system, [
        'location_id' => $location?->id,
    ]);
}

// ── Finding 1: No duplicate "Location" label in notification ──

describe('Location change notification dedup', function () {
    it('does not produce duplicate Location label when both location.details and location_id change', function () {
        $location = Location::factory()->create(['name' => 'Old Venue', 'city' => 'Berlin']);
        $game = createGameWithLocation($this->owner, $this->gameSystem, $location);

        $newVenue = Location::factory()->create([
            'name' => 'New Venue',
            'city' => 'Munich',
            'is_verified' => true,
            'venue_type' => VenueType::Cafe,
        ]);

        $participant = User::factory()->create();
        GameParticipant::factory()->create([
            'game_id' => $game->id,
            'user_id' => $participant->id,
        ]);

        Notification::fake();

        Livewire::actingAs($this->owner)->test(GamesPage::class)
            ->call('editGame', $game->id)
            ->set('edit_location_details', 'Changed details text')
            ->set('edit_location_id', $newVenue->id)
            ->call('saveGameEdit');

        // Verify the venue change reports exactly one Location-family column pair
        Notification::assertSentTo(
            $participant,
            EntityUpdated::class,
            fn (EntityUpdated $notification) => $notification->changedColumns === ['location', 'location_id']
        );
    });

    it('adds Location label when only location.details text changes', function () {
        $location = Location::factory()->create(['name' => 'Venue', 'city' => 'Berlin']);
        $game = createGameWithLocation($this->owner, $this->gameSystem, $location);

        $participant = User::factory()->create();
        GameParticipant::factory()->create([
            'game_id' => $game->id,
            'user_id' => $participant->id,
        ]);

        Notification::fake();

        Livewire::actingAs($this->owner)->test(GamesPage::class)
            ->call('editGame', $game->id)
            ->set('edit_location_details', 'New details text')
            ->call('saveGameEdit');

        Notification::assertSentTo(
            $participant,
            EntityUpdated::class,
            fn (EntityUpdated $notification) => in_array('location', $notification->changedColumns, true)
        );
    });

    it('adds Location label when only location_id changes', function () {
        $oldLocation = Location::factory()->create(['name' => 'Old Venue', 'city' => 'Berlin']);
        $game = createGameWithLocation($this->owner, $this->gameSystem, $oldLocation);

        $newVenue = Location::factory()->create([
            'name' => 'New Venue',
            'city' => 'Munich',
            'is_verified' => true,
            'venue_type' => VenueType::Cafe,
        ]);

        $participant = User::factory()->create();
        GameParticipant::factory()->create([
            'game_id' => $game->id,
            'user_id' => $participant->id,
        ]);

        Notification::fake();

        Livewire::actingAs($this->owner)->test(GamesPage::class)
            ->call('editGame', $game->id)
            ->set('edit_location_id', $newVenue->id)
            ->call('saveGameEdit');

        Notification::assertSentTo(
            $participant,
            EntityUpdated::class,
            fn (EntityUpdated $notification) => in_array('location_id', $notification->changedColumns, true)
        );
    });

    it('notifies participants when arrival instructions change', function () {
        $game = createGameWithVenue($this->owner, $this->gameSystem);

        $participant = User::factory()->create();
        GameParticipant::factory()->create([
            'game_id' => $game->id,
            'user_id' => $participant->id,
        ]);

        Notification::fake();

        Livewire::actingAs($this->owner)->test(GamesPage::class)
            ->call('editGame', $game->id)
            ->set('edit_location_instructions', 'Ring the bell twice')
            ->call('saveGameEdit');

        // Instructions updates now surface to participants too — arrival
        // details are exactly what someone needs before leaving the house.
        $freshGame = $game->fresh();
        expect($freshGame->location_instructions)->toBe('Ring the bell twice');
        Notification::assertSentTo(
            $participant,
            EntityUpdated::class,
            fn (EntityUpdated $notification) => in_array('location_instructions', $notification->changedColumns, true)
        );
    });
});

// ── Finding 3: Location data pre-loaded from controller, not queried in blade ──

describe('Location data pre-loaded in edit modal', function () {
    it('pre-loads location name/city/address when opening edit modal', function () {
        $location = Location::factory()->create([
            'name' => 'Board Game Cafe',
            'city' => 'Berlin',
            'address' => 'Main St 5',
        ]);
        $game = createGameWithLocation($this->owner, $this->gameSystem, $location);

        Livewire::actingAs($this->owner)->test(GamesPage::class)
            ->call('editGame', $game->id)
            ->assertSet('edit_location_id', $location->id)
            ->assertSet('edit_location_name', 'Board Game Cafe')
            ->assertSet('edit_location_city', 'Berlin')
            ->assertSet('edit_location_address', 'Main St 5');
    });

    it('handles null location gracefully in edit modal', function () {
        $game = createGameWithLocation($this->owner, $this->gameSystem);

        Livewire::actingAs($this->owner)->test(GamesPage::class)
            ->call('editGame', $game->id)
            ->assertSet('edit_location_name', '')
            ->assertSet('edit_location_city', '')
            ->assertSet('edit_location_address', '');
    });
});

// ── Finding 5: Implicit auth guard on venue actions ──

describe('Venue action auth guard', function () {
    it('venue search actions require active edit context', function () {
        // Seed a verified venue so the guard is actually tested —
        // without it, the test passes because search returns empty regardless.
        Location::factory()->create([
            'name' => 'Should Not Appear',
            'city' => 'Berlin',
            'is_verified' => true,
            'venue_type' => VenueType::Cafe,
            'latitude' => 52.52,
            'longitude' => 13.40,
        ]);

        // The place actions are guarded the same way: without an edit context
        // none of them reaches the geocoder.
        editVenueFakeNothing();

        $component = Livewire::actingAs($this->owner)->test(GamesPage::class);

        // These should silently no-op without an active edit context
        $component
            ->set('edit_venue_query', 'Should Not Appear')
            ->call('editSearchVenues')
            ->assertSet('edit_venue_results', [])
            ->call('editClearLocation')
            ->assertSet('edit_location_id', null)
            ->set('edit_place_name', 'Café Berlin')
            ->call('editSearchPlace')
            ->assertSet('edit_place_searched', false)
            ->assertSet('edit_place_candidates', [])
            ->call('editChoosePlace', 0)
            ->assertSet('edit_candidate_key', null)
            ->call('editUseTypedPlace')
            ->assertSet('edit_candidate_key', null);

        Http::assertNothingSent();
    });
});

// ── Trait integration: venue actions work through the trait ──

describe('EditsVenueLocation trait integration', function () {
    it('selects a verified venue via editSelectVenue', function () {
        $game = createGameWithLocation($this->owner, $this->gameSystem);

        $venue = Location::factory()->create([
            'name' => 'Test Venue',
            'city' => 'Berlin',
            'is_verified' => true,
            'venue_type' => VenueType::Cafe,
        ]);

        Livewire::actingAs($this->owner)->test(GamesPage::class)
            ->call('editGame', $game->id)
            ->call('editSelectVenue', $venue->id)
            ->assertSet('edit_location_id', $venue->id)
            ->assertSet('edit_location_name', 'Test Venue')
            ->assertSet('edit_location_city', 'Berlin');
    });

    it('ignores non-verified location in editSelectVenue', function () {
        $game = createGameWithLocation($this->owner, $this->gameSystem);

        $unverified = Location::factory()->create([
            'name' => 'Not Verified',
            'city' => 'Berlin',
            'is_verified' => false,
        ]);

        Livewire::actingAs($this->owner)->test(GamesPage::class)
            ->call('editGame', $game->id)
            ->call('editSelectVenue', $unverified->id)
            ->assertSet('edit_location_id', $game->location_id); // unchanged
    });

    it('clears location state via editClearLocation', function () {
        $location = Location::factory()->create(['name' => 'Venue', 'city' => 'Berlin']);
        $game = createGameWithLocation($this->owner, $this->gameSystem, $location);

        Livewire::actingAs($this->owner)->test(GamesPage::class)
            ->call('editGame', $game->id)
            ->call('editClearLocation')
            ->assertSet('edit_location_id', null)
            ->assertSet('edit_location_name', '')
            ->assertSet('edit_location_city', '')
            ->assertSet('edit_candidate_key', null);
    });

    it('returns venue search results as arrays not stdClass', function () {
        $game = createGameWithLocation($this->owner, $this->gameSystem);

        Location::factory()->create([
            'name' => 'Board Game Cafe',
            'city' => 'Munich',
            'is_verified' => true,
            'venue_type' => VenueType::Cafe,
        ]);

        $result = Livewire::actingAs($this->owner)->test(GamesPage::class)
            ->call('editGame', $game->id)
            ->set('edit_venue_query', 'Board')
            ->call('editSearchVenues')
            ->assertSet('edit_venue_searched', true)
            ->get('edit_venue_results');

        expect($result)->toHaveCount(1);
        expect($result[0])->toBeArray();
        expect($result[0])->toHaveKeys(['id', 'name', 'city', 'address', 'venue_type', 'distance_km']);
        expect($result[0]['name'])->toBe('Board Game Cafe');
    });
});

// ── The place intake: the modal chooses, the save creates (M086/S05-T04) ──
//
// The modal never writes to `locations`: a chosen place is a server-held key
// until saveGameEdit() resolves it through VenueIntakeService. No row exists
// before the save — every test that reaches a choice asserts the count — and
// anything a host must see or click is asserted on the rendered HTML
// (KNOWLEDGE L417). One Http::fake callback per test: callbacks stack.

describe('EditsVenueLocation — place intake', function () {
    it('shows the geocoder candidates and creates the place only when the game is saved', function () {
        // Hub-fixture serialization: see serializeCityRegistryWrites() in tests/Pest.php.
        serializeCityRegistryWrites();
        editVenueFakeGeocoder([editVenueCafeResult()]);
        $game = createGameWithLocation($this->owner, $this->gameSystem);
        $locations = Location::count();

        $modal = editVenueTypedPlace($game, 'Café Berlin', 'Torstraße 1', 'Berlin')
            ->call('editSearchPlace')
            ->assertHasNoErrors()
            ->assertSet('edit_place_searched', true)
            // The candidates are on screen, each behind its own Choose control.
            ->assertSeeHtml('wire:click="editChoosePlace(0)"')
            // Enter in a search box searches: Livewire adds no .prevent itself, so
            // without it the key would fall through to the enclosing form's save.
            ->assertSeeHtml('wire:keydown.enter.prevent="editSearchPlace"')
            ->assertDontSeeHtml('wire:keydown.enter="')
            ->assertSee('Café Berlin, Torstraße 1, Mitte, Berlin, Deutschland')
            ->call('editChoosePlace', 0)
            // The choice is all that is kept: a name, and the control to drop it.
            ->assertSet('edit_location_id', null)
            ->assertSet('edit_location_name', 'Café Berlin')
            ->assertSee(__('location.content_place_created_on_save'))
            ->assertSeeHtml('wire:click="editClearLocation"')
            ->assertDontSee(__('venues.placeholder_search_venues'));

        // ONE search, for the typed text, restricted to no country (the host has no home area).
        $sent = editVenueSentQueries();

        expect($sent)->toHaveCount(1)
            ->and($sent[0]['q'])->toBe('Café Berlin, Torstraße 1, Berlin')
            ->and($sent[0])->not->toHaveKey('countrycodes')
            // The key is the only thing the modal holds: no row exists before the save.
            ->and($modal->get('edit_candidate_key'))->toStartWith('venue-candidate:')
            ->and(Location::count())->toBe($locations);

        $modal->call('saveGameEdit')
            ->assertHasNoErrors()
            ->assertSet('editingGameId', null);

        $place = Location::withoutGlobalScope('unmerged')->where('osm_id', 240109033)->firstOrFail();

        expect(Location::count())->toBe($locations + 1)
            ->and($place->venueStatus())->toBe(Location::VENUE_STATUS_SUGGESTED)
            ->and($place->source)->toBe('venue')
            ->and($place->is_verified)->toBeFalse()
            ->and($place->name)->toBe('Café Berlin')
            ->and($place->address)->toBe('Torstraße 1')
            ->and($place->city)->toBe('Berlin')
            ->and($place->osm_type)->toBe('N')
            ->and($place->osm_class)->toBe('amenity')
            ->and($place->wikidata_id)->toBe('Q1234567')
            ->and((float) $place->latitude)->toEqual(52.5288)
            ->and($game->fresh()->location_id)->toBe($place->getKey())
            // The search, then the one hub lookup for the created row.
            ->and(Http::recorded())->toHaveCount(2);
    });

    it('creates nothing when the modal is cancelled after a place was chosen', function () {
        editVenueFakeGeocoder([editVenueCafeResult()]);
        $game = createGameWithLocation($this->owner, $this->gameSystem);
        $locations = Location::count();

        editVenueTypedPlace($game, 'Café Berlin', 'Torstraße 1', 'Berlin')
            ->call('editSearchPlace')
            ->call('editChoosePlace', 0)
            ->assertSet('edit_candidate_key', fn (?string $key): bool => $key !== null)
            ->call('cancelEdit')
            ->assertSet('editingGameId', null)
            ->assertSet('edit_candidate_key', null)
            ->assertSet('edit_location_id', null);

        expect(Location::count())->toBe($locations)
            ->and($game->fresh()->location_id)->toBeNull()
            // The search is all that ever reached the geocoder: no hub lookup.
            ->and(Http::recorded())->toHaveCount(1);
    });

    it('reuses a stored venue and creates nothing', function () {
        editVenueFakeNothing();
        $game = createGameWithLocation($this->owner, $this->gameSystem);
        $venue = Location::factory()->create([
            'name' => 'Board Game Cafe',
            'city' => 'Berlin',
            'is_verified' => true,
            'venue_type' => VenueType::Cafe,
        ]);
        $locations = Location::count();

        Livewire::actingAs($this->owner)->test(GamesPage::class)
            ->call('editGame', $game->id)
            ->set('edit_venue_query', 'Board')
            ->call('editSearchVenues')
            ->assertSeeHtml("wire:click=\"editSelectVenue('{$venue->id}')\"")
            ->call('editSelectVenue', $venue->id)
            ->call('saveGameEdit')
            ->assertHasNoErrors()
            ->assertSet('editingGameId', null);

        expect($game->fresh()->location_id)->toBe($venue->id)
            ->and(Location::count())->toBe($locations);

        // A stored venue is the one path that never needs the geocoder.
        Http::assertNothingSent();
    });

    it('replaces a chosen place with a stored venue, and drops the key', function () {
        editVenueFakeGeocoder([editVenueCafeResult()]);
        $game = createGameWithLocation($this->owner, $this->gameSystem);
        $venue = Location::factory()->create([
            'name' => 'Board Game Cafe',
            'city' => 'Berlin',
            'is_verified' => true,
            'venue_type' => VenueType::Cafe,
        ]);

        editVenueTypedPlace($game, 'Café Berlin', 'Torstraße 1', 'Berlin')
            ->call('editSearchPlace')
            ->call('editChoosePlace', 0)
            ->call('editSelectVenue', $venue->id)
            ->assertSet('edit_candidate_key', null)
            ->assertSet('edit_location_id', $venue->id)
            // The stored venue replaces what was typed towards the place, so a
            // later save cannot read it as a place still waiting to be chosen.
            ->assertSet('edit_place_name', '')
            ->assertSee('Board Game Cafe')
            ->assertDontSee(__('location.content_place_created_on_save'))
            ->call('saveGameEdit')
            ->assertHasNoErrors();

        expect($game->fresh()->location_id)->toBe($venue->id)
            ->and(Location::count())->toBe(1)
            // The search only: nothing was created, so nothing was linked to a hub.
            ->and(Http::recorded())->toHaveCount(1);
    });

    it('keeps the typed text when the geocoder found nothing: the save creates a place without coordinates', function () {
        editVenueFakeGeocoder([]);
        $game = createGameWithLocation($this->owner, $this->gameSystem);
        $locations = Location::count();

        $modal = editVenueTypedPlace($game, 'My Spot', '12 Side St', 'Berlin')
            ->call('editSearchPlace')
            // A search that finds nothing is never a dead end.
            ->assertSee(__('location.content_no_place_matches'))
            ->assertSeeHtml('wire:click="editUseTypedPlace"')
            ->assertSee(__('location.action_use_name_as_entered', ['name' => 'My Spot']))
            ->call('editUseTypedPlace')
            ->assertSet('edit_location_name', 'My Spot')
            ->assertSet('edit_location_address', '12 Side St, Berlin')
            ->assertSee(__('location.content_place_created_on_save'));

        // The choice is a key for an empty list: no row exists before the save.
        expect(Location::count())->toBe($locations);

        $modal->call('saveGameEdit')->assertHasNoErrors();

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
            ->and($game->fresh()->location_id)->toBe($place->getKey())
            // The search only: a place without coordinates is never linked to a hub.
            ->and(Http::recorded())->toHaveCount(1);
    });

    it('refuses to save a place the host typed but never chose, and keeps the venue the game has', function () {
        editVenueFakeNothing();
        $game = createGameWithLocation($this->owner, $this->gameSystem);
        $locations = Location::count();

        // Typed in the address tab, with the stored venue still in place: the
        // save used to go through and keep the old venue, as if nothing was typed.
        $modal = editVenueTypedPlace($game, 'My Spot', '12 Side St', 'Berlin')
            ->call('saveGameEdit')
            ->assertHasErrors(['edit_place_name'])
            ->assertSee(__('location.error_place_not_chosen', [], 'en'));

        // After the ✕ it used to go through and save the game with no venue at all.
        $modal->call('editClearLocation')
            ->assertSet('edit_location_id', null)
            ->call('saveGameEdit')
            ->assertHasErrors(['edit_place_name']);

        expect($game->fresh()->location_id)->toBe($game->location_id)
            ->and(Location::count())->toBe($locations)
            ->and(Http::recorded())->toHaveCount(0);
    });

    it('refuses a typed place whose address line would overflow the edit form, where the host typed it', function () {
        // The save carries the address as one text — the street and the city —
        // capped at 255 characters by the edit form, which shows no error for
        // that field: a longer line used to fail the save with nothing on screen.
        editVenueFakeNothing();
        $game = createGameWithLocation($this->owner, $this->gameSystem);

        editVenueTypedPlace($game, 'My Spot', str_repeat('a', 201), 'Berlin')
            ->call('editSearchPlace')
            ->assertHasErrors(['edit_place_address'])
            ->call('editUseTypedPlace')
            ->assertHasErrors(['edit_place_address'])
            ->assertSet('edit_candidate_key', null)
            ->assertSet('edit_location_id', $game->location_id);

        Http::assertNothingSent();
    });

    it('saves with the longest address line the modal accepts, under the edit form\'s cap', function () {
        editVenueFakeNothing();
        $game = createGameWithLocation($this->owner, $this->gameSystem);
        $locations = Location::count();
        $address = str_repeat('a', 200);
        $city = str_repeat('b', 50);

        // 200 + ", " + 50: the edit form's rule for that line admits at most 255.
        editVenueTypedPlace($game, 'My Spot', $address, $city)
            ->call('editUseTypedPlace')
            ->assertHasNoErrors()
            ->assertSet('edit_location_address', $address.', '.$city)
            ->call('saveGameEdit')
            ->assertHasNoErrors();

        $place = Location::where('name', 'My Spot')->firstOrFail();

        expect(Location::count())->toBe($locations + 1)
            ->and($place->address)->toBe($address)
            ->and($place->city)->toBe($city)
            ->and($game->fresh()->location_id)->toBe($place->getKey());
        Http::assertNothingSent();
    });

    it('drops the candidates on a mode switch, so they are never chosen stale', function () {
        editVenueFakeGeocoder([editVenueCafeResult()]);
        $game = createGameWithLocation($this->owner, $this->gameSystem);

        editVenueTypedPlace($game, 'Café Berlin')
            ->call('editSearchPlace')
            ->assertSeeHtml('wire:click="editChoosePlace(0)"')
            ->call('editSetAddressMode', 'venue')
            ->assertSet('edit_address_mode', 'venue')
            ->assertSee(__('venues.placeholder_search_venues'))
            ->call('editSetAddressMode', 'address')
            // Back in the address tab the results are gone; the typed text stays.
            ->assertDontSeeHtml('wire:click="editChoosePlace(0)"')
            ->assertSet('edit_place_searched', false)
            ->assertSet('edit_place_name', 'Café Berlin');

        expect(Location::count())->toBe(0);
    });

    it('fails the save with the choose-again message when the chosen place expired, and creates nothing', function () {
        editVenueFakeGeocoder([editVenueCafeResult()]);
        $game = createGameWithLocation($this->owner, $this->gameSystem);
        $locations = Location::count();

        $modal = editVenueTypedPlace($game, 'Café Berlin', 'Torstraße 1', 'Berlin')
            ->call('editSearchPlace')
            ->call('editChoosePlace', 0);

        // Candidate lists live thirty minutes.
        $this->travel(31)->minutes();

        $modal->call('saveGameEdit')
            ->assertHasErrors(['edit_location_id'])
            ->assertSee(__('location.error_place_no_longer_available'))
            // The modal stays open, the choice is gone, the typed text stays for a new search.
            ->assertSet('editingGameId', $game->id)
            ->assertSet('edit_candidate_key', null)
            ->assertSet('edit_place_name', 'Café Berlin');

        expect($game->fresh()->location_id)->toBeNull()
            ->and(Location::count())->toBe($locations)
            // The search only: an expired key never reaches the hub.
            ->and(Http::recorded())->toHaveCount(1);
    });

    it('refuses a key that was issued to another member, and creates nothing', function () {
        editVenueFakeNothing();
        $game = createGameWithLocation($this->owner, $this->gameSystem);
        $foreign = app(VenueIntakeService::class)
            ->storeCandidates([editVenueCafeCandidate()], User::factory()->create()->getKey());
        $locations = Location::count();

        Livewire::actingAs($this->owner)->test(GamesPage::class)
            ->call('editGame', $game->id)
            ->set('edit_candidate_key', $foreign)
            ->set('edit_location_name', 'Café Berlin')
            ->call('saveGameEdit')
            ->assertHasErrors(['edit_location_id'])
            ->assertSee(__('location.error_place_no_longer_available'));

        expect(Location::count())->toBe($locations)
            ->and($game->fresh()->location_id)->toBeNull();

        Http::assertNothingSent();
    });

    it('takes the new place back when the agreement lock refuses the edit, and keeps the choice for the retry', function () {
        serializeCityRegistryWrites();
        editVenueFakeGeocoder([editVenueCafeResult()]);
        $game = createGameWithLocation($this->owner, $this->gameSystem);
        GameParticipant::factory()->create([
            'game_id' => $game->id,
            'user_id' => User::factory()->create()->id,
        ]);
        $locations = Location::count();

        $modal = editVenueTypedPlace($game, 'Café Berlin', 'Torstraße 1', 'Berlin')
            ->call('editSearchPlace')
            ->call('editChoosePlace', 0)
            // A Tier-1 change in the same request: the lock refuses the whole edit.
            ->set('edit_expected_duration', '4')
            ->call('saveGameEdit')
            ->assertHasErrors(['edit'])
            ->assertSet('editingGameId', $game->id);

        // The refusal took the new row back with it.
        expect(Location::count())->toBe($locations)
            ->and($game->fresh()->location_id)->toBeNull()
            ->and((float) $game->fresh()->expected_duration)->toBe(2.0)
            // The choice survived the refusal.
            ->and($modal->get('edit_candidate_key'))->toStartWith('venue-candidate:');

        // Once the Tier-1 change is gone, the same save creates the place.
        $modal->set('edit_expected_duration', '2')
            ->call('saveGameEdit')
            ->assertHasNoErrors();

        $place = Location::withoutGlobalScope('unmerged')->where('osm_id', 240109033)->firstOrFail();

        expect(Location::count())->toBe($locations + 1)
            ->and($place->venueStatus())->toBe(Location::VENUE_STATUS_SUGGESTED)
            ->and($game->fresh()->location_id)->toBe($place->getKey())
            ->and((float) $game->fresh()->expected_duration)->toBe(2.0);
    });

    it('resolves a chosen place whose venue was merged to the surviving venue, and creates nothing', function () {
        editVenueFakeNothing();
        $game = createGameWithLocation($this->owner, $this->gameSystem);
        $survivor = Location::factory()->create(['name' => 'Café Berlin', 'city' => 'Berlin']);
        $tombstone = Location::factory()->create(['name' => 'Café Berlin', 'city' => 'Berlin']);
        $tombstone->forceFill([
            'merged_into_id' => $survivor->id,
            'osm_type' => 'N',
            'osm_id' => 240109033,
            'osm_class' => 'amenity',
        ])->save();
        $key = app(VenueIntakeService::class)->storeCandidates([editVenueCafeCandidate()], $this->owner->getKey());
        $locations = Location::count();

        Livewire::actingAs($this->owner)->test(GamesPage::class)
            ->call('editGame', $game->id)
            ->set('edit_candidate_key', $key)
            ->set('edit_location_name', 'Café Berlin')
            ->call('saveGameEdit')
            ->assertHasNoErrors();

        expect($game->fresh()->location_id)->toBe($survivor->id)
            // Nothing was created: the tombstone resolved to its survivor.
            ->and(Location::count())->toBe($locations)
            // The survivor had no identity, so it took the candidate's; the
            // tombstone keeps resolving to it.
            ->and($survivor->fresh()->osm_id)->toBe(240109033)
            ->and(Location::withoutGlobalScope('unmerged')->findOrFail($tombstone->id)->isMerged())->toBeTrue();

        Http::assertNothingSent();
    });
});

// ── The venue fields are validated like every other field the modal writes ──

describe('venue fields are validated before they are written', function () {
    it('rejects a venue id that no venue has, and writes nothing', function (string $venueId, string $rule) {
        $game = createGameWithVenue($this->owner, $this->gameSystem);

        Livewire::actingAs($this->owner)->test(GamesPage::class)
            ->call('editGame', $game->id)
            ->set('edit_location_id', $venueId)
            ->call('saveGameEdit')
            ->assertHasErrors(['edit_location_id' => $rule])
            ->assertSet('editingGameId', $game->id);

        expect($game->fresh()->location_id)->toBeNull();
    })->with([
        'not an id' => ['not-a-venue', 'uuid'],
        'a well-formed id of no venue' => [(string) Str::uuid(), 'exists'],
    ]);

    it('rejects arrival instructions longer than a thousand characters', function () {
        $game = createGameWithVenue($this->owner, $this->gameSystem);

        Livewire::actingAs($this->owner)->test(GamesPage::class)
            ->call('editGame', $game->id)
            ->set('edit_location_instructions', str_repeat('a', 1001))
            ->call('saveGameEdit')
            ->assertHasErrors(['edit_location_instructions' => 'max'])
            ->assertSet('editingGameId', $game->id);

        expect($game->fresh()->location_instructions)->toBeNull();
    });

    it('rejects an over-long place key before anything is resolved or written', function () {
        editVenueFakeNothing();
        $game = createGameWithVenue($this->owner, $this->gameSystem);
        $locations = Location::count();

        Livewire::actingAs($this->owner)->test(GamesPage::class)
            ->call('editGame', $game->id)
            ->set('edit_candidate_key', str_repeat('k', 65))
            ->set('edit_location_name', 'Café Berlin')
            ->call('saveGameEdit')
            ->assertHasErrors(['edit_candidate_key' => 'max'])
            ->assertSet('editingGameId', $game->id);

        expect(Location::count())->toBe($locations)
            ->and($game->fresh()->location_id)->toBeNull();

        Http::assertNothingSent();
    });

    it('refuses a place search without a name, before the geocoder is asked', function () {
        editVenueFakeNothing();
        $game = createGameWithLocation($this->owner, $this->gameSystem);

        editVenueTypedPlace($game, '', 'Torstraße 1', 'Berlin')
            ->call('editSearchPlace')
            ->assertHasErrors(['edit_place_name' => 'required'])
            ->assertSet('edit_place_searched', false);

        Http::assertNothingSent();
    });
});

// ── Place intake fixtures ───────────────────────────────

/**
 * The Nominatim /search body for one café: node 240109033, amenity/cafe,
 * Torstraße 1, Berlin.
 *
 * @return array<string, mixed>
 */
function editVenueCafeResult(): array
{
    return [
        'osm_type' => 'node',
        'osm_id' => 240109033,
        'lat' => '52.5288',
        'lon' => '13.3994',
        'name' => 'Café Berlin',
        'display_name' => 'Café Berlin, Torstraße 1, Mitte, Berlin, Deutschland',
        'address' => [
            'road' => 'Torstraße',
            'house_number' => '1',
            'postcode' => '10119',
            'city' => 'Berlin',
            'country_code' => 'de',
        ],
        'addresstype' => 'amenity',
        'category' => 'amenity',
        'type' => 'cafe',
        'place_id' => 258812410,
        'extratags' => [
            'wikidata' => 'Q1234567',
        ],
    ];
}

/**
 * What GeocodingService::searchPlaces() makes of editVenueCafeResult().
 *
 * @return array<string, mixed>
 */
function editVenueCafeCandidate(): array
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
function editVenueBerlinReverse(): array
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
 * Answer the geocoder: /search with $searchBody and /reverse with the Berlin
 * hub; refuse any other request. Call serializeCityRegistryWrites() alongside
 * whenever a save may link a hub: the link creates one registry row.
 */
function editVenueFakeGeocoder(array $searchBody): void
{
    // No return type: Http::response() answers with a promise.
    Http::fake(function (HttpRequest $request) use ($searchBody) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        if (str_ends_with($path, '/search')) {
            return Http::response($searchBody, 200);
        }

        if (str_ends_with($path, '/reverse')) {
            return Http::response(editVenueBerlinReverse(), 200);
        }

        throw new RuntimeException('Unexpected request while editing: '.$request->method().' '.$request->uri());
    });
}

/**
 * Fail the test on any request at all.
 */
function editVenueFakeNothing(): void
{
    Http::fake(function (HttpRequest $request) {
        throw new RuntimeException('The edit modal must stay offline (still requested: '.$request->method().' '.$request->uri.')');
    });
}

/**
 * The query strings of the recorded geocoder requests, as they were sent.
 *
 * @return list<array<string, string>>
 */
function editVenueSentQueries(): array
{
    $queries = [];

    /** @var array{0: HttpRequest, 1: mixed} $pair */
    foreach (Http::recorded() as $pair) {
        $query = [];
        parse_str((string) parse_url($pair[0]->url(), PHP_URL_QUERY), $query);

        /** @var array<string, string> $query */
        $queries[] = $query;
    }

    return $queries;
}

/**
 * The owner's edit modal for the game, in the address tab, with a place typed in.
 */
function editVenueTypedPlace(Game $game, string $name, string $address = '', string $city = ''): Testable
{
    return Livewire::actingAs($game->owner)
        ->test(GamesPage::class)
        ->call('editGame', $game->id)
        ->call('editSetAddressMode', 'address')
        ->set('edit_place_name', $name)
        ->set('edit_place_address', $address)
        ->set('edit_place_city', $city);
}
