<?php

use App\Livewire\Components\NearbySessions;
use App\Livewire\Components\VenuePicker;
use App\Livewire\Discovery\AdventuresDiscovery;
use App\Livewire\Discovery\BoardGamesDiscovery;
use App\Livewire\Discovery\DiscoveryPage;
use App\Livewire\Venues\VenueDirectory;
use App\Models\City;
use App\Models\User;
use App\Services\Geohash;

use function Pest\Laravel\actingAs;

/**
 * Tests for the HasGuestLocation trait integration with Livewire components.
 *
 * A cell is all the trait holds (D352, D360): the browser reduces a device fix
 * to a geohash-5 cell before it sends anything, and the centre a search runs
 * from is derived on the server from that cell. Covers the trait's behavior,
 * guest vs authenticated user behavior, and E2E location flows.
 */

/** geohash-5 of central Berlin, per the PHP encoder. */
const BERLIN_CELL = 'u33dc';

/** geohash-5 of central Paris, per the PHP encoder. */
const PARIS_CELL = 'u09tv';

/** geohash-5 of lower Manhattan, per the PHP encoder. */
const NEW_YORK_CELL = 'dr5re';

/** geohash-5 of central London, per the PHP encoder. */
const LONDON_CELL = 'gcpvj';

describe('GuestLocation trait integration', function () {
    it('initializes with no location on mount', function () {
        Livewire\Livewire::test(DiscoveryPage::class)
            ->assertSet('guestCell', null)
            ->assertSet('guestLocationSource', null)
            ->assertSet('guestLocationLabel', null);
    });

    it('receives a cell via browser dispatch event', function () {
        Livewire\Livewire::test(DiscoveryPage::class)
            ->dispatch('guest-location-updated', cell: BERLIN_CELL, source: 'browser')
            ->assertSet('guestCell', BERLIN_CELL)
            ->assertSet('guestLocationSource', 'browser');
    });

    it('stores source from dispatch event', function () {
        Livewire\Livewire::test(DiscoveryPage::class)
            ->dispatch('guest-location-updated', cell: PARIS_CELL, source: 'manual')
            ->assertSet('guestLocationSource', 'manual');
    });

    it('treats a source it does not know as a typed one, never as a device fix', function () {
        Livewire\Livewire::test(DiscoveryPage::class)
            ->dispatch('guest-location-updated', cell: NEW_YORK_CELL)
            ->assertSet('guestLocationSource', 'manual');
    });

    it('ignores a value that is not a geohash-5 cell, before it costs anything', function () {
        // Nothing is adopted and no budget is spent: an invalid value is no
        // input (MEM2081 — a trailing newline used to pass for a cell).
        Livewire\Livewire::test(DiscoveryPage::class)
            ->dispatch('guest-location-updated', cell: "u33d9\n", source: 'browser')
            ->dispatch('guest-location-updated', cell: 'U33DC', source: 'browser')
            ->dispatch('guest-location-updated', cell: 'u33d', source: 'browser')
            ->dispatch('guest-location-updated', cell: '', source: 'browser')
            ->assertSet('guestCell', null)
            ->assertSet('guestLocationSource', null);
    });

    it('hasGuestLocation returns false initially', function () {
        $component = Livewire\Livewire::test(DiscoveryPage::class);
        expect($component->instance()->hasGuestLocation())->toBeFalse();
    });

    it('hasGuestLocation returns true after receiving a cell', function () {
        $component = Livewire\Livewire::test(DiscoveryPage::class)
            ->dispatch('guest-location-updated', cell: BERLIN_CELL, source: 'browser');
        expect($component->instance()->hasGuestLocation())->toBeTrue();
    });

    it('hasGuestLocation returns false for a cell a client forged into the snapshot', function () {
        // The public property is client-settable; every read validates again.
        $component = Livewire\Livewire::test(DiscoveryPage::class)
            ->set('guestCell', '52.52,13.405');

        expect($component->instance()->hasGuestLocation())->toBeFalse();
        expect($component->instance()->searchOrigin())->toBeNull();
    });

    it('derives the search origin from the cell centre, never from a stored fix', function () {
        $component = Livewire\Livewire::test(DiscoveryPage::class)
            ->dispatch('guest-location-updated', cell: BERLIN_CELL, source: 'browser');

        $centre = Geohash::cellCentre(BERLIN_CELL);

        expect($component->instance()->guestCoordinates())->toEqual(['lat' => $centre['lat'], 'lng' => $centre['lng']]);
        expect($component->instance()->searchOrigin())->toEqual(['lat' => $centre['lat'], 'lng' => $centre['lng'], 'source' => 'browser']);
    });

    it('exposes no coordinate property to the browser', function () {
        // D360: precise coordinates are never carried in component state.
        // The only location property is the cell; lat/lng are not properties at all.
        $properties = (new ReflectionClass(DiscoveryPage::class))->getProperties(ReflectionProperty::IS_PUBLIC);

        $locationProperties = array_map(fn (ReflectionProperty $p): string => $p->getName(), array_values(array_filter(
            $properties,
            fn (ReflectionProperty $p): bool => in_array($p->getName(), ['guestLat', 'guestLng', 'guestCell'], true),
        )));

        expect($locationProperties)->toEqual(['guestCell']);
    });

    it('clears location completely', function () {
        $component = Livewire\Livewire::test(DiscoveryPage::class)
            ->dispatch('guest-location-updated', cell: BERLIN_CELL, source: 'browser')
            ->call('clearLocation');

        expect($component->instance()->hasGuestLocation())->toBeFalse();
        $component
            ->assertSet('guestCell', null)
            ->assertSet('guestLocationSource', null)
            ->assertSet('guestLocationLabel', null);
    });

    it('overwrites location on subsequent dispatch', function () {
        Livewire\Livewire::test(DiscoveryPage::class)
            ->dispatch('guest-location-updated', cell: BERLIN_CELL, source: 'browser')
            ->assertSet('guestCell', BERLIN_CELL)
            ->dispatch('guest-location-updated', cell: PARIS_CELL, source: 'manual')
            ->assertSet('guestCell', PARIS_CELL)
            ->assertSet('guestLocationSource', 'manual');
    });

    it('source stays as browser when updated via browser', function () {
        $component = Livewire\Livewire::test(DiscoveryPage::class)
            ->dispatch('guest-location-updated', cell: BERLIN_CELL, source: 'browser')
            ->assertSet('guestLocationSource', 'browser');

        // Second browser update keeps source as browser
        $component->dispatch('guest-location-updated', cell: LONDON_CELL, source: 'browser')
            ->assertSet('guestLocationSource', 'browser');
    });
});

describe('Guest-location-updated event handler', function () {
    // (The previous describe name was "Cross-component location persistence"
    // but Livewire::test() creates isolated instances with no shared state —
    // the tests prove the event handler sets cell/source correctly, not
    // that location persists across instances.)

    it('component applies guest-location-updated event from browser', function () {
        $component1 = Livewire\Livewire::test(DiscoveryPage::class)
            ->dispatch('guest-location-updated', cell: NEW_YORK_CELL, source: 'browser');

        expect($component1->instance()->hasGuestLocation())->toBeTrue();

        $component2 = Livewire\Livewire::test(DiscoveryPage::class)
            ->dispatch('guest-location-updated', cell: NEW_YORK_CELL, source: 'browser');

        expect($component2->instance()->hasGuestLocation())->toBeTrue();
        $component2->assertSet('guestCell', NEW_YORK_CELL);
    });

    it('component applies an updated cell from a second dispatch', function () {
        Livewire\Livewire::test(DiscoveryPage::class)
            ->dispatch('guest-location-updated', cell: BERLIN_CELL, source: 'browser');

        $component2 = Livewire\Livewire::test(DiscoveryPage::class)
            ->dispatch('guest-location-updated', cell: PARIS_CELL, source: 'manual');

        $component2
            ->assertSet('guestCell', PARIS_CELL)
            ->assertSet('guestLocationSource', 'manual');
    });
});

describe('Guest vs authenticated user location behavior', function () {
    it('guests do not persist location server-side', function () {
        $component = Livewire\Livewire::test(DiscoveryPage::class)
            ->dispatch('guest-location-updated', cell: BERLIN_CELL, source: 'browser');

        expect($component->instance()->hasGuestLocation())->toBeTrue();
        expect(auth()->check())->toBeFalse();
    });

    it('authenticated users can receive guest location via trait', function () {
        $user = User::factory()->create();
        actingAs($user);

        $component = Livewire\Livewire::test(DiscoveryPage::class)
            ->dispatch('guest-location-updated', cell: BERLIN_CELL, source: 'browser');

        expect($component->instance()->hasGuestLocation())->toBeTrue();
        $component->assertSet('guestCell', BERLIN_CELL);
    });

    it('authenticated user with an existing home area still receives a guest cell', function () {
        $user = User::factory()->withHomeArea(City::factory()->canonical()->create())->create();
        actingAs($user);

        $component = Livewire\Livewire::test(DiscoveryPage::class)
            ->dispatch('guest-location-updated', cell: PARIS_CELL, source: 'manual');

        expect($component->instance()->hasGuestLocation())->toBeTrue();
        $component->assertSet('guestLocationSource', 'manual');
    });
});

describe('The search origin — a guest cell, else the member\'s home area', function () {
    it('is nothing for a guest without a cell', function () {
        expect(Livewire\Livewire::test(DiscoveryPage::class)->instance()->searchOrigin())->toBeNull();
    });

    it('is the member\'s home area when they have one and no browse cell', function () {
        $city = City::factory()->canonical(['latitude' => 52.52, 'longitude' => 13.405])->create();
        actingAs(User::factory()->withHomeArea($city)->create());

        expect(Livewire\Livewire::test(DiscoveryPage::class)->instance()->searchOrigin())
            ->toEqual(['lat' => 52.52, 'lng' => 13.405, 'source' => 'home']);
    });

    it('is the browse cell when the member has both: a cell set now wins over the area', function () {
        $city = City::factory()->canonical(['latitude' => 52.52, 'longitude' => 13.405])->create();
        actingAs(User::factory()->withHomeArea($city)->create());

        $centre = Geohash::cellCentre(PARIS_CELL);

        expect(
            Livewire\Livewire::test(DiscoveryPage::class)
                ->dispatch('guest-location-updated', cell: PARIS_CELL, source: 'manual')
                ->instance()->searchOrigin(),
        )->toEqual(['lat' => $centre['lat'], 'lng' => $centre['lng'], 'source' => 'manual']);
    });

    it('is nothing for a member without an area', function () {
        actingAs(User::factory()->create());

        expect(Livewire\Livewire::test(DiscoveryPage::class)->instance()->searchOrigin())->toBeNull();
    });
});

describe('End-to-end guest location flow', function () {
    it('guest receives browser location then manually searches city', function () {
        $component = Livewire\Livewire::test(DiscoveryPage::class)
            ->dispatch('guest-location-updated', cell: BERLIN_CELL, source: 'browser');

        expect($component->instance()->hasGuestLocation())->toBeTrue();
        $component->assertSet('guestLocationSource', 'browser');

        $component->dispatch('guest-location-updated', cell: PARIS_CELL, source: 'manual');
        $component
            ->assertSet('guestCell', PARIS_CELL)
            ->assertSet('guestLocationSource', 'manual');
    });

    it('guest can clear location and re-acquire it', function () {
        $component = Livewire\Livewire::test(DiscoveryPage::class)
            ->dispatch('guest-location-updated', cell: BERLIN_CELL, source: 'browser')
            ->call('clearLocation');

        expect($component->instance()->hasGuestLocation())->toBeFalse();

        $component->dispatch('guest-location-updated', cell: PARIS_CELL, source: 'manual');
        expect($component->instance()->hasGuestLocation())->toBeTrue();
    });

    it('multiple independent components each handle the same dispatch', function () {
        $comp1 = Livewire\Livewire::test(DiscoveryPage::class)
            ->dispatch('guest-location-updated', LONDON_CELL, 'browser');
        $comp2 = Livewire\Livewire::test(DiscoveryPage::class)
            ->dispatch('guest-location-updated', LONDON_CELL, 'browser');

        expect($comp1->instance()->hasGuestLocation())->toBeTrue();
        expect($comp2->instance()->hasGuestLocation())->toBeTrue();
    });
});

describe('The cached cell is replayed on mount, once, for every consumer', function () {
    it('replays the browser cache exactly once, through the trait hook', function (string $componentClass) {
        // Livewire calls mountHasGuestLocation() for every component using the
        // trait; a second replay in a consumer's mount() would spend a second
        // unit of the rate-limit budget for the same cell.
        $effects = Livewire\Livewire::test($componentClass)->effects;

        $replays = array_filter($effects['xjs'] ?? [], fn (array $js): bool => str_contains($js['expression'], 'getCachedCell'));

        expect($replays)->toHaveCount(1)
            ->and($effects['listeners'] ?? [])->toContain('guest-location-updated');
    })->with([
        'discovery page' => DiscoveryPage::class,
        'board-games discovery' => BoardGamesDiscovery::class,
        'adventures discovery' => AdventuresDiscovery::class,
        'nearby sessions' => NearbySessions::class,
        'venue directory' => VenueDirectory::class,
        'venue picker' => VenuePicker::class,
    ]);
});
