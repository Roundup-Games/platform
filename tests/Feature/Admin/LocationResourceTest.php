<?php

use App\Enums\VenueType;
use App\Filament\Resources\LocationResource;
use App\Filament\Resources\LocationResource\Pages\CreateLocation;
use App\Filament\Resources\LocationResource\Pages\EditLocation;
use App\Filament\Resources\LocationResource\Pages\ListLocations;
use App\Models\City;
use App\Models\CityCell;
use App\Models\Game;
use App\Models\Location;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\PermissionRegistrar;
use Tests\Traits\CapturesLogRecords;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\get;

uses(CapturesLogRecords::class);

// Hub-fixture serialization: see serializeCityRegistryWrites() in tests/Pest.php.
// Two cases create a hub row with a fixed slug AND a pinned OSM id — one
// INSERT holds the slug while it waits on the triple — one of them plus a
// fixed cell.
beforeEach(function () {
    serializeCityRegistryWrites();
    seedRoles();

    setPermissionsTeamId(null);
    app()[PermissionRegistrar::class]->forgetCachedPermissions();

    $this->platformAdmin = User::factory()->create();
    $this->platformAdmin->assignRole('Platform Admin');
    $this->platformAdmin->unsetRelations();

    $this->regularUser = User::factory()->create();

    // Set the Filament panel context for Livewire component testing
    Filament::setCurrentPanel('admin');
});

/**
 * A location an admin edits through the form, linked to its hub (D359).
 *
 * The edit form's city combobox accepts registry labels only, and a
 * Location save links nothing by itself (D366) — so a fixture that must
 * survive a form save carries the link and the hub's label from the start.
 * Springfield mirrors the registry row the create test seeds.
 *
 * @param  array<string, mixed>  $attributes
 */
function locationResourceHubLocation(array $attributes = []): Location
{
    $springfield = createHubCity('Springfield', 39.7817, -89.6501, ['country' => 'USA']);

    return Location::factory()->inCity($springfield)->create($attributes);
}

/**
 * The Nominatim /reverse body for one city-level object: the shape
 * GeocodingService::reverseCity() reduces to a registry lookup.
 */
function locationResourceNominatimBody(string $name, string $countryCode, int $osmId): array
{
    return [
        'osm_type' => 'relation',
        'osm_id' => $osmId,
        'lat' => '39.78',
        'lon' => '-89.65',
        'name' => $name,
        'display_name' => $name.', United States',
        'address' => ['city' => $name, 'country_code' => $countryCode],
        'addresstype' => 'city',
        'category' => 'boundary',
        'type' => 'administrative',
        'extratags' => ['wikidata' => 'Q16557'],
    ];
}

/**
 * Answer every /reverse lookup with the body, and throw on any other
 * request, so an unexpected call fails the test (one callback per test:
 * callbacks stack, KNOWLEDGE L417).
 */
function locationResourceFakeReverse(array $body): void
{
    // No return type: Http::response() answers with a promise.
    Http::fake(function (HttpRequest $request) use ($body) {
        if (str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/reverse')) {
            return Http::response($body, 200);
        }

        throw new RuntimeException('Unexpected request while linking a location: '.$request->method().' '.$request->uri());
    });
}

// ── Access Control ──────────────────────────────────

describe('Access control', function () {
    test('Platform Admin can view location list', function () {
        actingAs($this->platformAdmin);
        get('/admin/locations')->assertSuccessful();
    });

    test('Platform Admin can view create location page', function () {
        actingAs($this->platformAdmin);
        get('/admin/locations/create')->assertSuccessful();
    });

    test('regular user cannot access LocationResource', function () {
        actingAs($this->regularUser);
        get('/admin/locations')->assertForbidden();
    });

    test('regular user cannot access location create page', function () {
        actingAs($this->regularUser);
        get('/admin/locations/create')->assertForbidden();
    });
});

// ── CRUD via Filament ───────────────────────────────

describe('CRUD operations', function () {
    test('Platform Admin can create a location via Filament', function () {
        actingAs($this->platformAdmin);

        // D173 intake standard: city comes from the registry combobox —
        // seed the cluster (the known-city flow), country is ISO-3.
        City::factory()->create(['city' => 'Springfield', 'slug' => 'springfield']);

        Livewire\Livewire::test(CreateLocation::class)
            ->fillForm([
                'name' => 'Test Venue',
                'address' => '123 Main St',
                'city' => 'Springfield',
                'country' => 'USA',
                // Verified is on by default, and a verified venue needs a type.
                'venue_type' => VenueType::Cafe->value,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        assertDatabaseHas('locations', [
            'name' => 'Test Venue',
            'city' => 'Springfield',
            'country' => 'USA',
        ]);
    });

    // M086/S10-T03: a venue an admin creates is admin approval (D358), so the
    // create page defaults to verified — an unverified unreferenced row is
    // pruned after 24 h whatever its source (D361) — and stamps its source.
    test('the create page offers Verified Venue on by default', function () {
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(CreateLocation::class)
            ->assertFormSet(['is_verified' => true]);
    });

    test('a venue created in the back office is verified from the start and carries the admin source', function () {
        actingAs($this->platformAdmin);
        City::factory()->create(['city' => 'Springfield', 'slug' => 'springfield']);

        Livewire\Livewire::test(CreateLocation::class)
            ->fillForm([
                'name' => 'Back Office Venue',
                'address' => '1 Admin Way',
                'city' => 'Springfield',
                'country' => 'USA',
                'venue_type' => VenueType::Cafe->value,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $venue = Location::query()->where('name', 'Back Office Venue')->firstOrFail();

        expect($venue->is_verified)->toBeTrue()
            ->and($venue->venue_type)->toBe(VenueType::Cafe)
            ->and($venue->venueStatus())->toBe(Location::VENUE_STATUS_VERIFIED)
            ->and($venue->source)->toBe('admin');
    });

    test('a verified venue needs a venue type: the create form refuses one without it', function () {
        // The public venue page the Verified badge stands for exists only for a
        // venue with a commercial type (Location::scopePublicVenuePage). A
        // typeless verified row promised a page it could not have.
        actingAs($this->platformAdmin);
        City::factory()->create(['city' => 'Springfield', 'slug' => 'springfield']);

        Livewire\Livewire::test(CreateLocation::class)
            ->fillForm([
                'name' => 'Typeless Venue',
                'address' => '3 Admin Way',
                'city' => 'Springfield',
                'country' => 'USA',
            ])
            ->call('create')
            ->assertHasFormErrors(['venue_type' => 'required']);

        expect(Location::query()->where('name', 'Typeless Venue')->exists())->toBeFalse();
    });

    test('an admin can create a suggested row on purpose', function () {
        actingAs($this->platformAdmin);
        City::factory()->create(['city' => 'Springfield', 'slug' => 'springfield']);

        Livewire\Livewire::test(CreateLocation::class)
            ->fillForm([
                'name' => 'Suggested Venue',
                'address' => '2 Admin Way',
                'city' => 'Springfield',
                'country' => 'USA',
                'is_verified' => false,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $venue = Location::query()->where('name', 'Suggested Venue')->firstOrFail();

        expect($venue->is_verified)->toBeFalse()
            ->and($venue->source)->toBe('admin');
    });

    test('the edit form shows the stored flag, never the create default', function () {
        $unverified = Location::factory()->create(['is_verified' => false]);
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(EditLocation::class, ['record' => $unverified->getRouteKey()])
            ->assertFormSet(['is_verified' => false]);
    });

    test('turning Verified on asks for the venue type, on the edit form too', function () {
        City::factory()->create(['city' => 'Springfield', 'slug' => 'springfield']);
        $venue = Location::factory()->create(['is_verified' => false, 'city' => 'Springfield']);
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(EditLocation::class, ['record' => $venue->getRouteKey()])
            ->fillForm(['is_verified' => true])
            ->call('save')
            ->assertHasFormErrors(['venue_type' => 'required']);

        expect($venue->fresh()->is_verified)->toBeFalse();
    });

    test('turning Verified on with a venue type saves', function () {
        // The edit form accepts only a registry city label, so the venue needs one.
        City::factory()->create(['city' => 'Springfield', 'slug' => 'springfield']);
        $venue = Location::factory()->create(['is_verified' => false, 'city' => 'Springfield']);
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(EditLocation::class, ['record' => $venue->getRouteKey()])
            ->fillForm(['is_verified' => true, 'venue_type' => VenueType::Cafe->value])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($venue->fresh()->is_verified)->toBeTrue()
            ->and($venue->fresh()->venue_type)->toBe(VenueType::Cafe);
    });

    test('Platform Admin can edit a location via Filament', function () {
        $location = locationResourceHubLocation(['name' => 'Original Name']);
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(EditLocation::class, ['record' => $location->getRouteKey()])
            ->fillForm([
                'name' => 'Updated Name',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($location->fresh()->name)->toBe('Updated Name');
    });
});

// ── Operational Parameters (M056/S05) ──────────────

describe('Operational Parameters', function () {
    test('Platform Admin can create a location with operational parameters', function () {
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(CreateLocation::class)
            ->fillForm([
                'name' => 'Operational Venue',
                'venue_type' => VenueType::Cafe->value,
                'overlap_guidance' => 'Back-to-back slots are allowed.',
                'fee_display' => '€5 cover',
                'house_rules' => 'No outside food.',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $location = Location::where('name', 'Operational Venue')->first();
        expect($location)
            ->venue_metadata->toBe([
                'overlap_guidance' => 'Back-to-back slots are allowed.',
                'fee_display' => '€5 cover',
                'house_rules' => 'No outside food.',
            ]);
    });

    test('create leaves the three operational keys as null when none provided', function () {
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(CreateLocation::class)
            ->fillForm(['name' => 'No Params Venue', 'venue_type' => VenueType::Cafe->value])
            ->call('create')
            ->assertHasNoFormErrors();

        $location = Location::where('name', 'No Params Venue')->first();
        expect($location->venue_metadata)->toBe([
            'overlap_guidance' => null,
            'fee_display' => null,
            'house_rules' => null,
        ]);
    });

    test('edit form hydrates operational parameters from venue_metadata', function () {
        $location = locationResourceHubLocation([
            'venue_metadata' => [
                'overlap_guidance' => 'Existing overlap guidance.',
                'fee_display' => 'Existing fee.',
                'house_rules' => 'Existing rules.',
                'approved_from_ticket' => 'TICKET-XYZ',
            ],
        ]);
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(EditLocation::class, ['record' => $location->getRouteKey()])
            ->assertFormSet([
                'overlap_guidance' => 'Existing overlap guidance.',
                'fee_display' => 'Existing fee.',
                'house_rules' => 'Existing rules.',
            ]);
    });

    test('saving operational parameters preserves other venue_metadata keys', function () {
        $location = locationResourceHubLocation([
            'venue_metadata' => [
                'approved_from_ticket' => 'TICKET-ABC',
                'proposed_by_user_id' => 'uuid-123',
            ],
        ]);
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(EditLocation::class, ['record' => $location->getRouteKey()])
            ->fillForm([
                'overlap_guidance' => 'New overlap guidance.',
                'fee_display' => 'New fee.',
                'house_rules' => 'New rules.',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $metadata = $location->fresh()->venue_metadata;
        expect($metadata)
            ->toHaveKey('overlap_guidance', 'New overlap guidance.')
            ->toHaveKey('fee_display', 'New fee.')
            ->toHaveKey('house_rules', 'New rules.')
            ->toHaveKey('approved_from_ticket', 'TICKET-ABC')
            ->toHaveKey('proposed_by_user_id', 'uuid-123');
    });

    test('saving with unchanged values round-trips operational parameters', function () {
        $location = locationResourceHubLocation([
            'venue_metadata' => [
                'overlap_guidance' => 'Stable overlap.',
                'fee_display' => 'Stable fee.',
                'house_rules' => 'Stable rules.',
            ],
        ]);
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(EditLocation::class, ['record' => $location->getRouteKey()])
            ->fillForm([
                'overlap_guidance' => 'Stable overlap.',
                'fee_display' => 'Stable fee.',
                'house_rules' => 'Stable rules.',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($location->fresh()->venue_metadata)
            ->overlap_guidance->toBe('Stable overlap.')
            ->fee_display->toBe('Stable fee.')
            ->house_rules->toBe('Stable rules.');
    });

    test('clearing operational parameters persists null and preserves other keys', function () {
        $location = locationResourceHubLocation([
            'venue_metadata' => [
                'overlap_guidance' => 'Was set.',
                'fee_display' => 'Was set.',
                'house_rules' => 'Was set.',
                'approved_from_ticket' => 'TICKET-KEEP',
            ],
        ]);
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(EditLocation::class, ['record' => $location->getRouteKey()])
            ->fillForm([
                'overlap_guidance' => '',
                'fee_display' => '',
                'house_rules' => '',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $metadata = $location->fresh()->venue_metadata;
        expect($metadata)
            ->overlap_guidance->toBeNull()
            ->fee_display->toBeNull()
            ->house_rules->toBeNull()
            ->approved_from_ticket->toBe('TICKET-KEEP');
    });
});

// ── Verify Action ───────────────────────────────────

describe('Verify action', function () {
    test('verify action sets is_verified to true and sets venue type', function () {
        $location = Location::factory()->create([
            'is_verified' => false,
            'venue_type' => null,
        ]);
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(ListLocations::class)
            ->callTableAction('verify', $location, [
                'venue_type' => VenueType::Flgs->value,
            ]);

        expect($location->fresh())
            ->is_verified->toBeTrue()
            ->venue_type->toBe(VenueType::Flgs);
    });

    test('verify action is not visible on already verified locations', function () {
        $location = Location::factory()->create([
            'is_verified' => true,
            'venue_type' => VenueType::Cafe,
        ]);
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(ListLocations::class)
            ->assertTableActionHidden('verify', record: $location);
    });
});

// ── Unverify Action ─────────────────────────────────

describe('Unverify action', function () {
    test('unverify action sets is_verified to false and clears venue type', function () {
        $location = Location::factory()->create([
            'is_verified' => true,
            'venue_type' => VenueType::Cafe,
        ]);
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(ListLocations::class)
            ->callTableAction('unverify', $location);

        $fresh = $location->fresh();
        expect($fresh->is_verified)->toBeFalse();
        expect($fresh->venue_type)->toBeNull();
    });

    test('unverify action is not visible on unverified locations', function () {
        $location = Location::factory()->create([
            'is_verified' => false,
        ]);
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(ListLocations::class)
            ->assertTableActionHidden('unverify', record: $location);
    });
});

// ── Merge Action ────────────────────────────────────

describe('Merge action', function () {
    test('merge action reassigns games and keeps the source as a tombstone', function () {
        $source = Location::factory()->create(['name' => 'Duplicate Venue']);
        $target = Location::factory()->create(['name' => 'Correct Venue']);
        $game = Game::factory()->create(['location_id' => $source->id]);

        actingAs($this->platformAdmin);

        Livewire\Livewire::test(ListLocations::class)
            ->mountTableAction('merge', $source)
            ->setTableActionData([
                'target_location_id' => $target->id,
            ])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        // Source is kept as a tombstone pointing at the target (D358)...
        assertDatabaseHas('locations', ['id' => $source->id, 'merged_into_id' => $target->id]);
        // ...and the `unmerged` scope hides it from every default read.
        expect(Location::find($source->id))->toBeNull();
        // Target should still exist
        assertDatabaseHas('locations', ['id' => $target->id, 'merged_into_id' => null]);
        // Game should be reassigned
        expect($game->fresh()->location_id)->toBe($target->id);
    });

    test('the merge notification counts games, events and campaigns only', function () {
        // A member's home area is a hub, not a venue (D351; S07-T01): the
        // merge moved no users and the notification says so by omission.
        $source = Location::factory()->create(['name' => 'Duplicate Venue']);
        $target = Location::factory()->create(['name' => 'Correct Venue']);
        Game::factory()->create(['location_id' => $source->id]);
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(ListLocations::class)
            ->mountTableAction('merge', $source)
            ->setTableActionData([
                'target_location_id' => $target->id,
            ])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors()
            ->assertNotified(
                Notification::make()
                    ->title('Locations merged successfully')
                    ->success()
                    ->body('Moved 1 games, 0 events, 0 campaigns to Correct Venue. The duplicate is kept as a tombstone that resolves to it; it is listed only under Lifecycle = Merged.')
            );
    });

    test('a member is not a reference of a venue: no Users column, no Users relation manager', function () {
        $hub = createHubCity('Springfield', 39.7817, -89.6501, ['country' => 'USA']);
        Location::factory()->inCity($hub)->create(['name' => 'Member Hub Venue']);
        User::factory()->withHomeArea($hub)->create();
        actingAs($this->platformAdmin);

        $table = Livewire\Livewire::test(ListLocations::class)->instance()->getTable();

        expect($table->getColumns())->not->toHaveKey('users_count')
            ->and(collect(LocationResource::getRelations())->map(fn (string $manager): string => $manager::getRelationshipName())->all())
            ->toBe(['games', 'events']);
    });

    test('merge action rejects merging into self', function () {
        $location = Location::factory()->create(['name' => 'Solo Venue']);
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(ListLocations::class)
            ->mountTableAction('merge', $location)
            ->setTableActionData([
                'target_location_id' => $location->id,
            ])
            ->callMountedTableAction();

        // Location should still exist
        assertDatabaseHas('locations', ['id' => $location->id]);
    });
});

// ── City Select ────────────────────────────────────

// The label comes from the registry and nowhere else (D173, D359): the
// Select offers registry labels, has no create option, and may be empty.
// The label is display text — the hub link (locations.city_id) is written
// only by CityRegistryService::linkToCity() and a merge (D366).
describe('City select', function () {
    test('city select has no create option', function () {
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(CreateLocation::class)
            ->assertFormFieldExists('city', function (Select $select): bool {
                return ! $select->hasCreateOptionActionFormSchema()
                    && $select->getCreateOptionUsing() === null
                    && $select->getCreateOptionAction() === null;
            });
    });

    test('a city label that is not a registry row is rejected on save and makes no hub', function () {
        createHubCity('Springfield', 39.7817, -89.6501, ['country' => 'USA']);
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(CreateLocation::class)
            ->fillForm([
                'name' => 'Off-registry Venue',
                'city' => 'Shelbyville',
            ])
            ->call('create')
            ->assertHasFormErrors(['city' => 'in']);

        expect(Location::query()->where('name', 'Off-registry Venue')->exists())->toBeFalse()
            ->and(City::count())->toBe(1);

        Http::assertNothingSent();
    });

    test('a location saves with an empty city label and keeps its hub link', function () {
        $location = locationResourceHubLocation(['name' => 'Labelless Venue']);
        $hub = City::query()->where('slug', 'springfield')->firstOrFail();
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(EditLocation::class, ['record' => $location->getRouteKey()])
            ->fillForm(['city' => null])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($location->fresh()->city)->toBeNull()
            ->and($location->fresh()->city_id)->toBe($hub->id);
    });

    test('edit form shows the linked hub and its canonical identity', function () {
        $hub = createHubCity('Springfield', 39.7817, -89.6501, [
            'country' => 'USA',
            'osm_type' => 'R',
            'osm_id' => 62422,
            'osm_class' => 'boundary',
            'wikidata_id' => 'Q16557',
        ]);
        $location = Location::factory()->inCity($hub)->create(['name' => 'Linked Venue']);
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(EditLocation::class, ['record' => $location->getRouteKey()])
            ->assertSee('Springfield — /cities/springfield (discovered)')
            ->assertSee('Hub OSM type')
            ->assertSee('relation')
            ->assertSee('62422')
            ->assertSee('boundary')
            ->assertSee('Q16557')
            ->assertSee('39.7817000, -89.6501000');

        expect($hub->fresh()->osm_id)->toBe(62422);
    });

    test('edit form hides the hub identity of an unlinked location', function () {
        $location = Location::factory()->create(['city' => 'Springfield']);
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(EditLocation::class, ['record' => $location->getRouteKey()])
            ->assertSee('Not linked — use "Link hub from coordinates" in the list.')
            ->assertDontSee('Hub OSM type');
    });
});

// ── Link Hub Action ────────────────────────────────

// The one admin path to the geocoder (D366): an explicit, per-location call
// on CityRegistryService::linkToCity(). It reports the linked hub, and a
// geocoder that returns nothing is a warning, never an error.
describe('Link hub action', function () {
    test('links the location to the city the geocoder resolves for its coordinates', function () {
        locationResourceFakeReverse(locationResourceNominatimBody('Springfield', 'us', 62422));
        $location = Location::factory()->create([
            'city' => 'Some typed label',
            'country' => 'USA',
            'latitude' => 39.7817,
            'longitude' => -89.6501,
        ]);
        $this->captureLogRecords();
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(ListLocations::class)
            ->callTableAction('linkHub', $location)
            ->assertHasNoTableActionErrors()
            ->assertNotified(
                Notification::make()
                    ->title('City hub linked')
                    ->body('Springfield — /cities/springfield (discovered)')
                    ->success()
            );

        $city = City::query()->where('osm_id', 62422)->firstOrFail();

        expect($location->fresh()->city_id)->toBe($city->id)
            ->and($location->fresh()->city)->toBe('Some typed label')
            ->and($city->city)->toBe('Springfield')
            ->and($city->country)->toBe('USA')
            ->and($city->osm_type)->toBe('R')
            ->and($city->osm_class)->toBe('boundary')
            ->and($city->wikidata_id)->toBe('Q16557')
            ->and(City::count())->toBe(1)
            ->and(CityCell::query()->where('city_id', $city->id)->count())->toBe(1)
            ->and($this->logRecord('Location linked to city hub via admin panel')['context']['city_id'])->toBe($city->id);

        Http::assertSentCount(1);
    });

    test('warns and changes nothing when the geocoder returns no city', function () {
        locationResourceFakeReverse(['error' => 'Unable to geocode']);
        $location = Location::factory()->create([
            'latitude' => 39.7817,
            'longitude' => -89.6501,
        ]);
        $this->captureLogRecords();
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(ListLocations::class)
            ->callTableAction('linkHub', $location)
            ->assertHasNoTableActionErrors()
            ->assertNotified(
                Notification::make()
                    ->title('No city hub resolved')
                    ->body('The geocoder returned no city for the area of these coordinates. The link was not changed and nothing was created.')
                    ->warning()
            );

        expect($location->fresh()->city_id)->toBeNull()
            ->and(City::count())->toBe(0)
            ->and(CityCell::count())->toBe(0)
            ->and($this->logRecord('cityhub.resolve_failed')['context']['reason'])->toBe('no_result');

        Http::assertSentCount(1);
    });

    test('warns and keeps the current hub when the geocoder returns no city for a linked location', function () {
        locationResourceFakeReverse(['error' => 'Unable to geocode']);
        $hub = createHubCity('Springfield', 39.7817, -89.6501, ['country' => 'USA']);
        $location = Location::factory()->inCity($hub)->create([
            'latitude' => 39.7817,
            'longitude' => -89.6501,
        ]);
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(ListLocations::class)
            ->callTableAction('linkHub', $location)
            ->assertNotified(
                Notification::make()
                    ->title('No city hub resolved')
                    ->body('The geocoder returned no city for the area of these coordinates. The link was not changed and nothing was created.')
                    ->warning()
            )
            ->assertNotNotified(
                Notification::make()
                    ->title('City hub linked')
                    ->success()
            );

        expect($location->fresh()->city_id)->toBe($hub->id)
            ->and(City::count())->toBe(1);

        Http::assertSentCount(1);
    });

    test('is offered only for a location with coordinates', function () {
        $placed = Location::factory()->create(['latitude' => 39.7817, 'longitude' => -89.6501]);
        $unplaced = Location::factory()->create(['latitude' => null, 'longitude' => null]);
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(ListLocations::class)
            ->assertTableActionVisible('linkHub', record: $placed)
            ->assertTableActionHidden('linkHub', record: $unplaced);
    });

    // M086/S10-T03: Filament lands on the edit page after a create, so the
    // explicit link is one click away there too — the same action, the same
    // rule (D366: a link is an admin action on the record, never a save).
    test('is offered on the edit page under the same rule and links the same way', function () {
        locationResourceFakeReverse(locationResourceNominatimBody('Springfield', 'us', 62422));
        $location = Location::factory()->create([
            'city' => 'Some typed label',
            'country' => 'USA',
            'latitude' => 39.7817,
            'longitude' => -89.6501,
        ]);
        $unplaced = Location::factory()->create(['latitude' => null, 'longitude' => null]);
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(EditLocation::class, ['record' => $location->getRouteKey()])
            ->assertActionVisible('linkHub')
            ->callAction('linkHub')
            ->assertHasNoActionErrors()
            ->assertNotified(
                Notification::make()
                    ->title('City hub linked')
                    ->body('Springfield — /cities/springfield (discovered)')
                    ->success()
            );

        $city = City::query()->where('osm_id', 62422)->firstOrFail();

        expect($location->fresh()->city_id)->toBe($city->id)
            ->and($location->fresh()->city)->toBe('Some typed label');

        Http::assertSentCount(1);

        // No coordinates, no action — as in the list.
        Livewire\Livewire::test(EditLocation::class, ['record' => $unplaced->getRouteKey()])
            ->assertActionHidden('linkHub');
    });
});

// ── Lifecycle and identity (D357, D358) ──────────

// The lifecycle is derived (Location::venueStatus()): suggested, verified
// or merged. This resource is the one reader that opts out of the `unmerged`
// scope, so the exclusion is explicit in the lifecycle filter: a tombstone
// is visible only when the filter says "merged".
describe('Lifecycle', function () {
    test('the lifecycle column reads each row\'s state', function () {
        $suggested = Location::factory()->create(['name' => 'Host Place']);
        $verified = Location::factory()->verifiedVenue()->create(['name' => 'Public Venue']);
        $tombstone = Location::factory()->mergedInto($verified)->create(['name' => 'Duplicate Venue']);
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(ListLocations::class)
            ->assertTableColumnStateSet('lifecycle', 'Suggested', $suggested)
            ->assertTableColumnStateSet('lifecycle', 'Verified', $verified)
            ->filterTable('lifecycle', 'merged')
            ->assertTableColumnStateSet('lifecycle', 'Merged', $tombstone);
    });

    test('the lifecycle filter lists one state at a time', function (string $state) {
        $suggested = Location::factory()->create(['name' => 'Host Place']);
        $verified = Location::factory()->verifiedVenue()->create(['name' => 'Public Venue']);
        $tombstone = Location::factory()->mergedInto($verified)->create(['name' => 'Duplicate Venue']);
        actingAs($this->platformAdmin);

        $rows = ['suggested' => $suggested, 'verified' => $verified, 'merged' => $tombstone];

        Livewire\Livewire::test(ListLocations::class)
            ->filterTable('lifecycle', $state)
            ->assertCanSeeTableRecords([$rows[$state]])
            ->assertCanNotSeeTableRecords(array_values(array_diff_key($rows, [$state => true])));
    })->with(['suggested', 'verified', 'merged']);

    test('a tombstone is hidden by default and visible under the merged filter', function () {
        $survivor = Location::factory()->create(['name' => 'Surviving Venue']);
        $tombstone = Location::factory()->mergedInto($survivor)->create(['name' => 'Duplicate Venue']);
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(ListLocations::class)
            ->assertCanSeeTableRecords([$survivor])
            ->assertCanNotSeeTableRecords([$tombstone])
            ->filterTable('lifecycle', 'merged')
            ->assertCanSeeTableRecords([$tombstone])
            ->assertCanNotSeeTableRecords([$survivor]);
    });

    test('the merged-into column names the survivor and links to its edit page', function () {
        $survivor = Location::factory()->create(['name' => 'Surviving Venue']);
        $tombstone = Location::factory()->mergedInto($survivor)->create(['name' => 'Duplicate Venue']);
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(ListLocations::class)
            ->filterTable('lifecycle', 'merged')
            ->assertTableColumnStateSet('merged_into', 'Surviving Venue', $tombstone)
            // Under the filter the survivor is not a row of its own, so its
            // name and edit URL can only come from the tombstone's column.
            ->assertSee('Surviving Venue')
            ->assertSeeHtml(LocationResource::getUrl('edit', ['record' => $survivor]));
    });

    test('the OSM identity column names the object and reads absent without one', function () {
        $identified = Location::factory()->create([
            'name' => 'Identified Place',
            'osm_type' => 'N',
            'osm_id' => 1234567,
            'osm_class' => 'amenity',
            'wikidata_id' => 'Q1234',
        ]);
        $legacy = Location::factory()->create(['name' => 'Legacy Place']);
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(ListLocations::class)
            ->assertTableColumnStateSet('osm_identity', 'node 1234567 (amenity)', $identified)
            ->assertTableColumnStateSet('osm_identity', '—', $legacy)
            ->assertTableColumnStateSet('merged_into', '—', $identified);
    });

    test('no state-changing action is offered on a tombstone', function () {
        $survivor = Location::factory()->create(['name' => 'Surviving Venue']);
        // Unverified with coordinates, so verify, merge and link hub would
        // all be offered; and a verified one, so that only the lifecycle
        // can hide unverify.
        $unverified = Location::factory()->mergedInto($survivor)->create([
            'name' => 'Unverified Duplicate',
            'latitude' => 39.7817,
            'longitude' => -89.6501,
        ]);
        $verified = Location::factory()->verifiedVenue()->mergedInto($survivor)->create([
            'name' => 'Verified Duplicate',
        ]);
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(ListLocations::class)
            ->filterTable('lifecycle', 'merged')
            ->assertTableActionVisible('edit', record: $unverified)
            ->assertTableActionHidden('verify', record: $unverified)
            ->assertTableActionHidden('merge', record: $unverified)
            ->assertTableActionHidden('linkHub', record: $unverified)
            ->assertTableActionHidden('unverify', record: $verified);
    });

    test('a tombstone is never merged again, even when the merge action is invoked directly', function () {
        $survivor = Location::factory()->create(['name' => 'Surviving Venue']);
        $tombstone = Location::factory()->mergedInto($survivor)->create(['name' => 'Duplicate Venue']);
        $third = Location::factory()->create(['name' => 'Third Venue']);
        actingAs($this->platformAdmin);

        // Replays the wire calls a crafted request would make past the
        // hidden action. Whether Filament refuses the hidden action or the
        // closure's own re-check does, nothing may be merged.
        Livewire\Livewire::test(ListLocations::class)
            ->filterTable('lifecycle', 'merged')
            ->mountTableAction('merge', $tombstone)
            ->setTableActionData(['target_location_id' => $third->id])
            ->callMountedTableAction()
            ->assertNotNotified(
                Notification::make()
                    ->title('Locations merged successfully')
                    ->success()
            );

        assertDatabaseHas('locations', ['id' => $tombstone->id, 'merged_into_id' => $survivor->id]);
        assertDatabaseHas('locations', ['id' => $third->id, 'merged_into_id' => null]);
    });

    test('the edit page opens a tombstone and shows what it merged into', function () {
        $survivor = Location::factory()->create(['name' => 'Surviving Venue']);
        $tombstone = Location::factory()->mergedInto($survivor)->create([
            'name' => 'Duplicate Venue',
            'osm_type' => 'N',
            'osm_id' => 1234567,
            'osm_class' => 'amenity',
            'wikidata_id' => 'Q1234',
        ]);
        actingAs($this->platformAdmin);

        get('/admin/locations/'.$tombstone->getKey().'/edit')->assertSuccessful();

        Livewire\Livewire::test(EditLocation::class, ['record' => $tombstone->getRouteKey()])
            ->assertSee('Surviving Venue')
            ->assertSeeHtml(LocationResource::getUrl('edit', ['record' => $survivor]))
            ->assertSee('node 1234567 (amenity)')
            ->assertSee('Q1234');
    });

    test('the edit form shows a live venue\'s identity read-only and saving leaves it unchanged', function () {
        $location = locationResourceHubLocation([
            'name' => 'Identified Venue',
            'osm_type' => 'W',
            'osm_id' => 987654,
            'osm_class' => 'amenity',
            'wikidata_id' => 'Q5678',
        ]);
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(EditLocation::class, ['record' => $location->getRouteKey()])
            ->assertSee('Suggested')
            ->assertSee('way 987654 (amenity)')
            ->assertSee('Q5678')
            ->assertDontSee('Merged into')
            ->fillForm(['name' => 'Renamed Venue'])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($location->fresh())
            ->name->toBe('Renamed Venue')
            ->osm_type->toBe('W')
            ->osm_id->toBe(987654)
            ->osm_class->toBe('amenity')
            ->wikidata_id->toBe('Q5678')
            ->merged_into_id->toBeNull();
    });
});

// ── Prune orphans (dry-run) ───────────────────────

// A look at the orphan prune (D361), never a run: the header action calls
// locations:prune-orphans with --dry-run and shows the output. The flag is
// fixed in the action; the destructive run is the scheduler's.
describe('Prune orphans (dry-run)', function () {
    test('deletes nothing', function () {
        // Three rows the nightly prune separates: an orphan past the grace
        // period, a verified row and a referenced one.
        $orphan = Location::factory()->create([
            'name' => 'Abandoned Place',
            'city' => 'Springfield',
            'created_at' => now()->subDays(2),
        ]);
        Location::factory()->verifiedVenue()->create([
            'name' => 'Public Venue',
            'created_at' => now()->subDays(2),
        ]);
        $inUse = Location::factory()->create([
            'name' => 'Used Place',
            'created_at' => now()->subDays(2),
        ]);
        Game::factory()->create(['location_id' => $inUse->id]);
        $this->captureLogRecords();
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(ListLocations::class)
            ->callAction(TestAction::make('pruneOrphansDryRun'))
            ->assertNotified(
                Notification::make()
                    ->title('Prune dry-run — nothing was deleted')
                    ->body(sprintf(
                        '[DRY-RUN] Would delete 1 orphan location(s):<br>- %s Abandoned Place (Springfield) created %s',
                        $orphan->id,
                        $orphan->created_at->diffForHumans(),
                    ))
                    ->info()
            );

        expect(Location::withoutGlobalScope('unmerged')->count())->toBe(3);

        // The command's own record of the run says dry-run and deleted 0 — and, since
        // M086/S10-T03, which rows went: none.
        expect($this->logRecord('locations.prune')['context'])->toBe([
            'count' => 1,
            'deleted' => 0,
            'deleted_ids' => [],
            'dry_run' => true,
            'hours' => 24,
        ]);
        expect($this->logRecord('Location orphan prune dry-run via admin panel')['context'])
            ->toBe(['exit_code' => 0, 'requested_by' => $this->platformAdmin->id]);
    });

    test('reports when there is nothing to prune', function () {
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(ListLocations::class)
            ->callAction(TestAction::make('pruneOrphansDryRun'))
            ->assertNotified(
                Notification::make()
                    ->title('Prune dry-run — nothing was deleted')
                    ->body('No orphan locations found.')
                    ->info()
            );
    });

    test('reports a failed command instead of pretending success', function () {
        // The dry-run flag is pinned in the call and never taken from the
        // request; a non-zero exit is a danger notification.
        Artisan::shouldReceive('call')
            ->once()
            ->with('locations:prune-orphans', ['--dry-run' => true])
            ->andReturn(1);
        Artisan::shouldReceive('output')->andReturn('SQLSTATE[08006] connection refused');
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(ListLocations::class)
            ->callAction(TestAction::make('pruneOrphansDryRun'))
            ->assertNotified(
                Notification::make()
                    ->title('Prune dry-run failed')
                    ->body('SQLSTATE[08006] connection refused')
                    ->danger()
            )
            ->assertNotNotified(
                Notification::make()
                    ->title('Prune dry-run — nothing was deleted')
                    ->info()
            );
    });
});
