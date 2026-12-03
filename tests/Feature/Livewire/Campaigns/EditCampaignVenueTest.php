<?php

use App\Enums\VenueType;
use App\Livewire\Campaigns\CampaignsPage;
use App\Models\Campaign;
use App\Models\CampaignParticipant;
use App\Models\GameSystem;
use App\Models\Location;
use App\Models\User;
use App\Notifications\EntityUpdated;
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

function createOwnedCampaignWithLocation(User $owner, GameSystem $system, ?Location $location = null): Campaign
{
    return Campaign::create([
        'owner_id' => $owner->id,
        'game_system_id' => $system->id,
        'name' => ['en' => 'Test Campaign'],
        'description' => ['en' => 'Original description'],
        'session_duration' => 3,
        'visibility' => 'public',
        'status' => 'active',
        'recurrence' => 'weekly',
        'time_of_day' => '19:00',
        'language' => 'en',
        'location_id' => $location?->id,
    ]);
}

// ── Finding 2: Campaign uses common.field_location, not games.field_location ──

describe('Campaign location notification uses shared i18n key', function () {
    it('uses common.field_location for campaign location change notification', function () {
        $oldLocation = Location::factory()->create(['name' => 'Old Venue', 'city' => 'Berlin']);
        $campaign = createOwnedCampaignWithLocation($this->owner, $this->gameSystem, $oldLocation);

        $newVenue = Location::factory()->create([
            'name' => 'New Venue',
            'city' => 'Munich',
            'is_verified' => true,
            'venue_type' => VenueType::Cafe,
        ]);

        $participant = User::factory()->create();
        CampaignParticipant::factory()->create([
            'campaign_id' => $campaign->id,
            'user_id' => $participant->id,
        ]);

        Notification::fake();

        Livewire::actingAs($this->owner)->test(CampaignsPage::class)
            ->call('editCampaign', $campaign->id)
            ->set('edit_location_id', $newVenue->id)
            ->call('saveCampaignEdit');

        // Verify the notification reports the venue column
        Notification::assertSentTo(
            $participant,
            EntityUpdated::class,
            fn (EntityUpdated $notification) => in_array('location_id', $notification->changedColumns, true)
        );
    });

    it('uses common.field_description for campaign description change', function () {
        $campaign = createOwnedCampaignWithLocation($this->owner, $this->gameSystem);

        $participant = User::factory()->create();
        CampaignParticipant::factory()->create([
            'campaign_id' => $campaign->id,
            'user_id' => $participant->id,
        ]);

        Notification::fake();

        Livewire::actingAs($this->owner)->test(CampaignsPage::class)
            ->call('editCampaign', $campaign->id)
            ->set('edit_description', 'New description')
            ->call('saveCampaignEdit');

        // Verify the notification reports the description column
        Notification::assertSentTo(
            $participant,
            EntityUpdated::class,
            fn (EntityUpdated $notification) => in_array('description', $notification->changedColumns, true)
        );
    });
});

// Validation note (M077/S01): the 'pre-loaded edit modal' and 'EditsVenueLocation
// trait integration' describes (5 tests) were cut — EditGameVenueTest covers the
// shared trait more deeply through the game surface (3 field_location variants,
// non-verified rejection, search-context, stdClass guard). The campaign-side
// notification i18n tests above are the unique campaign-surface contracts.

// ── The place intake on the campaign surface (M086/S05-T04) ──
//
// The trait is shared with the game modal, where EditGameVenueTest proves the
// contract case by case. What is pinned here is that the campaign's save path
// goes through the same intake: a chosen place is a key until the save, a
// cancel creates nothing, a stored venue is reused, and a refused edit takes
// the new row back. One Http::fake callback per test (KNOWLEDGE L417).

describe('CampaignsPage — place intake', function () {
    it('creates the chosen place only when the campaign is saved', function () {
        // Hub-fixture serialization: see serializeCityRegistryWrites() in tests/Pest.php.
        serializeCityRegistryWrites();
        editCampaignVenueFakeGeocoder([editCampaignVenueCafeResult()]);
        $campaign = createOwnedCampaignWithLocation($this->owner, $this->gameSystem);
        $locations = Location::count();

        $modal = editCampaignVenueTypedPlace($campaign, 'Café Berlin', 'Torstraße 1', 'Berlin')
            ->call('editSearchPlace')
            ->assertHasNoErrors()
            ->assertSeeHtml('wire:click="editChoosePlace(0)"')
            ->call('editChoosePlace', 0)
            ->assertSet('edit_location_id', null)
            ->assertSet('edit_location_name', 'Café Berlin')
            ->assertSee(__('location.content_place_created_on_save'));

        // The key is the only thing the modal holds: no row exists before the save.
        expect($modal->get('edit_candidate_key'))->toStartWith('venue-candidate:')
            ->and(Location::count())->toBe($locations);

        $modal->call('saveCampaignEdit')
            ->assertHasNoErrors()
            ->assertSet('editingCampaignId', null);

        $place = Location::withoutGlobalScope('unmerged')->where('osm_id', 240109033)->firstOrFail();

        expect(Location::count())->toBe($locations + 1)
            ->and($place->venueStatus())->toBe(Location::VENUE_STATUS_SUGGESTED)
            ->and($place->source)->toBe('venue')
            ->and($place->address)->toBe('Torstraße 1')
            ->and($place->osm_type)->toBe('N')
            ->and($campaign->fresh()->location_id)->toBe($place->getKey())
            // The search, then the one hub lookup for the created row.
            ->and(Http::recorded())->toHaveCount(2);
    });

    it('creates nothing when the modal is cancelled after a place was chosen', function () {
        editCampaignVenueFakeGeocoder([editCampaignVenueCafeResult()]);
        $campaign = createOwnedCampaignWithLocation($this->owner, $this->gameSystem);
        $locations = Location::count();

        editCampaignVenueTypedPlace($campaign, 'Café Berlin', 'Torstraße 1', 'Berlin')
            ->call('editSearchPlace')
            ->call('editChoosePlace', 0)
            ->assertSet('edit_candidate_key', fn (?string $key): bool => $key !== null)
            ->call('cancelEdit')
            ->assertSet('editingCampaignId', null)
            ->assertSet('edit_candidate_key', null);

        expect(Location::count())->toBe($locations)
            ->and($campaign->fresh()->location_id)->toBeNull()
            ->and(Http::recorded())->toHaveCount(1);
    });

    it('reuses a stored venue and creates nothing', function () {
        editCampaignVenueFakeNothing();
        $campaign = createOwnedCampaignWithLocation($this->owner, $this->gameSystem);
        $venue = Location::factory()->create([
            'name' => 'Board Game Cafe',
            'city' => 'Berlin',
            'is_verified' => true,
            'venue_type' => VenueType::Cafe,
        ]);
        $locations = Location::count();

        Livewire::actingAs($this->owner)->test(CampaignsPage::class)
            ->call('editCampaign', $campaign->id)
            ->set('edit_venue_query', 'Board')
            ->call('editSearchVenues')
            ->assertSeeHtml("wire:click=\"editSelectVenue('{$venue->id}')\"")
            ->call('editSelectVenue', $venue->id)
            ->call('saveCampaignEdit')
            ->assertHasNoErrors()
            ->assertSet('editingCampaignId', null);

        expect($campaign->fresh()->location_id)->toBe($venue->id)
            ->and(Location::count())->toBe($locations);

        // A stored venue is the one path that never needs the geocoder.
        Http::assertNothingSent();
    });

    it('fails the save with the choose-again message when the chosen place expired, and creates nothing', function () {
        editCampaignVenueFakeGeocoder([editCampaignVenueCafeResult()]);
        $campaign = createOwnedCampaignWithLocation($this->owner, $this->gameSystem);
        $locations = Location::count();

        $modal = editCampaignVenueTypedPlace($campaign, 'Café Berlin', 'Torstraße 1', 'Berlin')
            ->call('editSearchPlace')
            ->call('editChoosePlace', 0);

        // Candidate lists live thirty minutes.
        $this->travel(31)->minutes();

        $modal->call('saveCampaignEdit')
            ->assertHasErrors(['edit_location_id'])
            ->assertSee(__('location.error_place_no_longer_available'))
            // The modal stays open, the choice is gone, the typed text stays for a new search.
            ->assertSet('editingCampaignId', $campaign->id)
            ->assertSet('edit_candidate_key', null)
            ->assertSet('edit_place_name', 'Café Berlin');

        expect($campaign->fresh()->location_id)->toBeNull()
            ->and(Location::count())->toBe($locations)
            ->and(Http::recorded())->toHaveCount(1);
    });

    it('takes the new place back when the agreement lock refuses the edit, and keeps the choice for the retry', function () {
        serializeCityRegistryWrites();
        editCampaignVenueFakeGeocoder([editCampaignVenueCafeResult()]);
        $campaign = createOwnedCampaignWithLocation($this->owner, $this->gameSystem);
        CampaignParticipant::factory()->create([
            'campaign_id' => $campaign->id,
            'user_id' => User::factory()->create()->id,
        ]);
        $locations = Location::count();

        $modal = editCampaignVenueTypedPlace($campaign, 'Café Berlin', 'Torstraße 1', 'Berlin')
            ->call('editSearchPlace')
            ->call('editChoosePlace', 0)
            // A Tier-1 change in the same request: the lock refuses the whole edit.
            ->set('edit_session_duration', '4')
            ->call('saveCampaignEdit')
            ->assertHasErrors(['edit'])
            ->assertSet('editingCampaignId', $campaign->id);

        // The refusal took the new row back with it; the choice survived it.
        expect(Location::count())->toBe($locations)
            ->and($campaign->fresh()->location_id)->toBeNull()
            ->and((float) $campaign->fresh()->session_duration)->toBe(3.0)
            ->and($modal->get('edit_candidate_key'))->toStartWith('venue-candidate:');

        // Once the Tier-1 change is gone, the same save creates the place.
        $modal->set('edit_session_duration', '3')
            ->call('saveCampaignEdit')
            ->assertHasNoErrors();

        $place = Location::withoutGlobalScope('unmerged')->where('osm_id', 240109033)->firstOrFail();

        expect(Location::count())->toBe($locations + 1)
            ->and($campaign->fresh()->location_id)->toBe($place->getKey())
            ->and((float) $campaign->fresh()->session_duration)->toBe(3.0);
    });
});

// ── The venue fields are validated like every other field the modal writes ──

describe('venue fields are validated before they are written', function () {
    it('rejects a venue id that no venue has, and writes nothing', function (string $venueId, string $rule) {
        $campaign = createOwnedCampaignWithLocation($this->owner, $this->gameSystem);

        Livewire::actingAs($this->owner)->test(CampaignsPage::class)
            ->call('editCampaign', $campaign->id)
            ->set('edit_location_id', $venueId)
            ->call('saveCampaignEdit')
            ->assertHasErrors(['edit_location_id' => $rule])
            ->assertSet('editingCampaignId', $campaign->id);

        expect($campaign->fresh()->location_id)->toBeNull();
    })->with([
        'not an id' => ['not-a-venue', 'uuid'],
        'a well-formed id of no venue' => [(string) Str::uuid(), 'exists'],
    ]);

    it('rejects arrival instructions longer than a thousand characters', function () {
        $campaign = createOwnedCampaignWithLocation($this->owner, $this->gameSystem);

        Livewire::actingAs($this->owner)->test(CampaignsPage::class)
            ->call('editCampaign', $campaign->id)
            ->set('edit_location_instructions', str_repeat('a', 1001))
            ->call('saveCampaignEdit')
            ->assertHasErrors(['edit_location_instructions' => 'max'])
            ->assertSet('editingCampaignId', $campaign->id);

        expect($campaign->fresh()->location_instructions)->toBeNull();
    });

    it('rejects an over-long place key before anything is resolved or written', function () {
        editCampaignVenueFakeNothing();
        $campaign = createOwnedCampaignWithLocation($this->owner, $this->gameSystem);
        $locations = Location::count();

        Livewire::actingAs($this->owner)->test(CampaignsPage::class)
            ->call('editCampaign', $campaign->id)
            ->set('edit_candidate_key', str_repeat('k', 65))
            ->set('edit_location_name', 'Café Berlin')
            ->call('saveCampaignEdit')
            ->assertHasErrors(['edit_candidate_key' => 'max'])
            ->assertSet('editingCampaignId', $campaign->id);

        expect(Location::count())->toBe($locations)
            ->and($campaign->fresh()->location_id)->toBeNull();

        Http::assertNothingSent();
    });
});

// ── Place intake fixtures ───────────────────────────────
//
// The twins of the fixtures in EditGameVenueTest.php, copied under their own
// names because both files declare global helpers.

/**
 * The Nominatim /search body for one café: node 240109033, Torstraße 1, Berlin.
 *
 * @return array<string, mixed>
 */
function editCampaignVenueCafeResult(): array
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
 * The Nominatim /reverse body for Berlin, relation 62422 — the hub a Berlin
 * place is linked to on creation.
 *
 * @return array<string, mixed>
 */
function editCampaignVenueBerlinReverse(): array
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
 * hub; refuse any other request.
 */
function editCampaignVenueFakeGeocoder(array $searchBody): void
{
    // No return type: Http::response() answers with a promise.
    Http::fake(function (HttpRequest $request) use ($searchBody) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        if (str_ends_with($path, '/search')) {
            return Http::response($searchBody, 200);
        }

        if (str_ends_with($path, '/reverse')) {
            return Http::response(editCampaignVenueBerlinReverse(), 200);
        }

        throw new RuntimeException('Unexpected request while editing: '.$request->method().' '.$request->uri());
    });
}

/**
 * Fail the test on any request at all.
 */
function editCampaignVenueFakeNothing(): void
{
    Http::fake(function (HttpRequest $request) {
        throw new RuntimeException('The edit modal must stay offline (still requested: '.$request->method().' '.$request->uri.')');
    });
}

/**
 * The owner's edit modal for the campaign, in the address tab, with a place typed in.
 */
function editCampaignVenueTypedPlace(Campaign $campaign, string $name, string $address = '', string $city = ''): Testable
{
    return Livewire::actingAs($campaign->owner)
        ->test(CampaignsPage::class)
        ->call('editCampaign', $campaign->id)
        ->call('editSetAddressMode', 'address')
        ->set('edit_place_name', $name)
        ->set('edit_place_address', $address)
        ->set('edit_place_city', $city);
}
