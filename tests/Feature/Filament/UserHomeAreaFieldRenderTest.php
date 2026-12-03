<?php

use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Models\City;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Placeholder;
use Spatie\Permission\PermissionRegistrar;

use function Pest\Laravel\actingAs;

//
// D351 — a member's home area is written by HomeAreaService alone. The admin
// user form shows it (city hub, neighborhood) and offers no way to change it:
// the location select that used to write users.location_id is gone, and an
// admin save leaves every home_* column as the member set it.
//

beforeEach(function () {
    seedRoles();

    setPermissionsTeamId(null);
    app()[PermissionRegistrar::class]->forgetCachedPermissions();

    $this->platformAdmin = User::factory()->create();
    $this->platformAdmin->assignRole('Platform Admin');
    $this->platformAdmin->unsetRelations();

    Filament::setCurrentPanel('admin');
});

/**
 * The nine home-area columns as the member's row holds them.
 *
 * @return array<string, mixed>
 */
function userHomeAreaFieldRenderColumns(User $member): array
{
    return $member->fresh()->only([
        'home_city_id', 'home_precision', 'home_latitude', 'home_longitude',
        'home_geohash_4', 'home_geohash_5', 'home_district', 'home_source', 'home_set_at',
    ]);
}

it('shows the home city and neighborhood as read-only placeholders', function () {
    $hub = City::factory()->canonical(['city' => 'Hubstadt', 'latitude' => 52.52, 'longitude' => 13.405])->create();
    $member = User::factory()->withHomeArea($hub, 'u33dc')->create(['home_district' => 'Kreuzberg']);

    actingAs($this->platformAdmin);

    $page = Livewire\Livewire::test(EditUser::class, ['record' => $member->getKey()]);

    $form = $page->instance();

    // The placeholders carry the member's area.
    expect($form->getSchemaComponent('form.home_city'))->toBeInstanceOf(Placeholder::class)
        ->and($form->getSchemaComponent('form.home_city')->getContent())->toBe('Hubstadt')
        ->and($form->getSchemaComponent('form.home_district'))->toBeInstanceOf(Placeholder::class)
        ->and($form->getSchemaComponent('form.home_district')->getContent())->toBe('Kreuzberg');

    // The page renders it.
    $page->assertSee('Home Area — City Hub')
        ->assertSee('Home Area — Neighborhood')
        ->assertSee('Hubstadt')
        ->assertSee('Kreuzberg');

    // No form input is named location_id any more: an admin never writes a
    // venue row onto a member.
    expect(preg_match('/\bname="[^"]*location_id[^"]*"/', $page->html()))->toBe(0);
});

it('renders no phone input', function () {
    // users.phone went with the cut-over (S07-T01): the contact phone an
    // admin sets is an event's, never a member's.
    $member = User::factory()->create();

    actingAs($this->platformAdmin);

    $html = Livewire\Livewire::test(EditUser::class, ['record' => $member->getKey()])->html();

    expect(preg_match('/\b(?:name|id|wire:model(?:\.live)?)="phone"/', $html))->toBe(0);
});

it('leaves the home area untouched when an admin saves the form', function () {
    $hub = City::factory()->canonical(['city' => 'Hubstadt', 'latitude' => 52.52, 'longitude' => 13.405])->create();
    $member = User::factory()->withHomeArea($hub, 'u33dc')->create(['home_district' => 'Kreuzberg']);
    $before = userHomeAreaFieldRenderColumns($member);

    actingAs($this->platformAdmin);

    Livewire\Livewire::test(EditUser::class, ['record' => $member->getKey()])
        ->fillForm(['name' => 'Renamed By Admin'])
        ->call('save')
        ->assertHasNoErrors();

    expect($member->fresh()->name)->toBe('Renamed By Admin')
        ->and(userHomeAreaFieldRenderColumns($member))->toEqual($before);
});

it('shows an empty neighborhood for a member at hub precision', function () {
    $hub = City::factory()->canonical(['city' => 'Hubstadt', 'latitude' => 52.52, 'longitude' => 13.405])->create();
    $member = User::factory()->withHomeArea($hub)->create();

    actingAs($this->platformAdmin);

    $form = Livewire\Livewire::test(EditUser::class, ['record' => $member->getKey()])->instance();

    expect($form->getSchemaComponent('form.home_city')->getContent())->toBe('Hubstadt')
        ->and($form->getSchemaComponent('form.home_district')->getContent())->toBe('—');
});

it('shows no home area for a member whose hub was deleted', function () {
    // An admin deleting a hub nulls home_city_id (ON DELETE SET NULL) and
    // leaves the other home columns behind; the form shows the member as
    // without a home area, not with a district that no longer describes them.
    $hub = City::factory()->canonical(['city' => 'Gone Hub', 'latitude' => 52.52, 'longitude' => 13.405])->create();
    $member = User::factory()->withHomeArea($hub, 'u33dc')->create(['home_district' => 'Kreuzberg']);
    $hub->delete();

    actingAs($this->platformAdmin);

    $page = Livewire\Livewire::test(EditUser::class, ['record' => $member->getKey()]);
    $form = $page->instance();

    expect($form->getSchemaComponent('form.home_city')->getContent())->toBe('—')
        ->and($form->getSchemaComponent('form.home_district')->getContent())->toBe('—');

    $page->assertDontSee('Kreuzberg');
});
