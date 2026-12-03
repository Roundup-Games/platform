<?php

use App\Enums\HomeAreaPrecision;
use App\Livewire\Components\AreaPicker;
use App\Livewire\Profile\Show;
use App\Models\City;
use App\Models\Location;
use App\Models\User;
use App\Services\HomeAreaService;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Traits\CapturesLogRecords;

//
// The profile's area editor (M086/S04-T03). The profile embeds AreaPicker in
// profile mode; the picker writes through HomeAreaService itself (D351, D353),
// so nothing on the profile waits on a child event (D328). This file pins two
// things: what the profile page shows — asserted on its rendered HTML
// (KNOWLEDGE L417), the wording through __() (K004) — and what a change
// leaves in the row, driven on the picker in profile mode the way
// OnboardingFlowTest drives it in onboarding mode.
//
// The retired surface is pinned by its absence: no address field, no phone
// field, and never a Location row for a member.
//

beforeEach(function () {
    Queue::fake();
    $this->captureLogRecords();
});

uses(CapturesLogRecords::class);

/** Berlin as a hub the registry holds. One fixed slug and no pinned OSM id: no registry lock is needed. */
function profileAreaBerlin(): City
{
    return createHubCity('Berlin', 52.5173885, 13.3951309);
}

/** Munich as the hub a change moves the member to. */
function profileAreaMunich(): City
{
    return createHubCity('Munich', 48.1375, 11.575);
}

// ── What the profile shows ─────────────────────────────

it('shows the area from the home area', function () {
    $user = User::factory()->withHomeArea(profileAreaBerlin())->create(['profile_complete' => true]);

    Livewire::actingAs($user)
        ->test(Show::class)
        ->assertSeeHtml('id="profile-area"')
        ->assertSeeHtml('data-area-state="confirmed"')
        ->assertSeeHtml(__('location.content_area_hub', ['city' => 'Berlin']));
});

it('shows the district at neighborhood precision', function () {
    // The service derives the district from the cell centre through the geocoder
    // (HomeAreaService::setNeighborhood); the profile shows the stored name.
    $user = User::factory()->withHomeArea(profileAreaBerlin(), 'u33db')->create(['profile_complete' => true]);
    $user->forceFill(['home_district' => 'Kreuzberg'])->save();

    Livewire::actingAs($user->fresh())
        ->test(Show::class)
        ->assertSeeHtml(__('location.content_area_neighborhood', ['city' => 'Berlin', 'district' => 'Kreuzberg']))
        ->assertDontSeeHtml(__('location.content_area_hub', ['city' => 'Berlin']));
});

it('offers the area editor when the member has no area', function () {
    $user = User::factory()->create(['profile_complete' => true]);

    Livewire::actingAs($user)
        ->test(Show::class)
        ->assertSeeHtml('id="profile-area"')
        ->assertSeeHtml(__('location.field_your_area'))
        ->assertSeeHtml('data-area-state="list"')
        ->assertSeeHtml('id="area-search"')
        // Profile mode is never skippable: the dashboard re-ask belongs to onboarding only.
        ->assertDontSeeHtml('wire:click="skip"');
});

it('renders no address input and no phone input', function () {
    $user = User::factory()->create(['profile_complete' => true]);

    Livewire::actingAs($user)
        ->test(Show::class)
        ->assertDontSeeHtml('id="profile-phone"')
        ->assertDontSee(__('common.field_phone'))
        ->assertDontSeeHtml('id="lp-city"')
        ->assertDontSeeHtml('id="lp-address"')
        ->assertDontSeeHtml('id="lp-neighborhood"')
        ->assertDontSeeHtml('wire:model="address"');
});

// ── What a change writes ───────────────────────────────

it('removes the area and clears every home column', function () {
    $berlin = profileAreaBerlin();
    $user = User::factory()->withHomeArea($berlin)->create(['profile_complete' => true]);
    expect($user->hasHomeArea())->toBeTrue();

    Livewire::actingAs($user)
        ->test(AreaPicker::class, ['mode' => 'profile'])
        ->assertSeeHtml('data-area-state="confirmed"')
        ->call('remove')
        ->assertDispatched('area-cleared')
        ->assertSeeHtml('data-area-state="list"')
        ->assertDontSeeHtml('data-area-state="confirmed"');

    $fresh = $user->fresh();
    expect($fresh->hasHomeArea())->toBeFalse()
        ->and($fresh->home_city_id)->toBeNull()
        ->and($fresh->home_precision)->toBeNull()
        ->and($fresh->home_latitude)->toBeNull()
        ->and($fresh->home_longitude)->toBeNull()
        ->and($fresh->home_geohash_4)->toBeNull()
        ->and($fresh->home_geohash_5)->toBeNull()
        ->and($fresh->home_district)->toBeNull()
        ->and($fresh->home_source)->toBeNull()
        ->and($fresh->home_set_at)->toBeNull()
        ->and($fresh->location_id)->toBeNull()
        ->and(Location::count())->toBe(0);

    // It was the service that cleared it: its own log line names the member and the hub left.
    $record = $this->logRecord('home_area.cleared');
    expect($record)->not->toBeNull()
        ->and($record['context']['city_id'])->toBe($berlin->id);

    // And the profile asks again
    Livewire::actingAs($fresh)
        ->test(Show::class)
        ->assertSeeHtml('data-area-state="list"')
        ->assertDontSeeHtml('data-area-state="confirmed"');
});

it('persists a change through HomeAreaService', function () {
    $munich = profileAreaMunich();
    $user = User::factory()->withHomeArea(profileAreaBerlin())->create(['profile_complete' => true]);

    Livewire::actingAs($user)
        ->test(AreaPicker::class, ['mode' => 'profile'])
        ->call('change')
        ->assertSeeHtml('data-area-state="list"')
        ->assertDontSeeHtml('data-area-state="confirmed"')
        ->call('chooseHub', $munich->id)
        ->call('confirm')
        ->assertDispatched('area-set')
        ->assertSeeHtml('data-area-state="confirmed"')
        ->assertSeeHtml(__('location.content_area_hub', ['city' => 'Munich']));

    $fresh = $user->fresh();
    expect($fresh->home_city_id)->toBe($munich->id)
        ->and($fresh->home_precision)->toBe(HomeAreaPrecision::Hub)
        ->and($fresh->home_source)->toBe(HomeAreaService::SOURCE_DECLARED)
        ->and($fresh->home_set_at)->not->toBeNull()
        ->and($fresh->home_latitude)->not->toBeNull()
        ->and($fresh->location_id)->toBeNull()
        ->and(Location::count())->toBe(0);

    // It was the service that wrote it: its own log line names the member, the hub, the
    // precision and the source — and carries no coordinate.
    $record = $this->logRecord('home_area.set');
    expect($record)->not->toBeNull()
        ->and($record['context']['user_id'])->toBe($user->id)
        ->and($record['context']['city_id'])->toBe($munich->id)
        ->and($record['context']['precision'])->toBe('hub')
        ->and($record['context']['source'])->toBe(HomeAreaService::SOURCE_DECLARED)
        ->and($record['context'])->not->toHaveKeys(['latitude', 'longitude', 'geohash', 'cell']);

    // What the service stored is what the profile shows
    Livewire::actingAs($fresh)
        ->test(Show::class)
        ->assertSeeHtml(__('location.content_area_hub', ['city' => 'Munich']))
        ->assertDontSeeHtml(__('location.content_area_hub', ['city' => 'Berlin']));
});
