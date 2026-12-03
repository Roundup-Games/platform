<?php

use App\Filament\Resources\EventResource\Pages\EditEvent;
use App\Models\Event;
use App\Models\User;
use Filament\Facades\Filament;
use Spatie\Permission\PermissionRegistrar;

use function Pest\Laravel\actingAs;

//
// M086 / S06 / T02 — the admin event form's contact phone takes the same
// Germany-first rule as the organizer forms (D364) and stores E.164 through
// the Event mutator.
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

it('stores a German number typed without its country code as E.164 through the admin form', function () {
    $event = Event::factory()->create();

    actingAs($this->platformAdmin);

    Livewire\Livewire::test(EditEvent::class, ['record' => $event->getKey()])
        ->fillForm(['contact_phone' => '030 1234567'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($event->fresh()->contact_phone)->toBe('+49301234567');
});

it('refuses input that is not a phone number through the admin form and keeps the stored number', function () {
    $event = Event::factory()->create(['contact_phone' => '030 1234567']);

    actingAs($this->platformAdmin);

    Livewire\Livewire::test(EditEvent::class, ['record' => $event->getKey()])
        ->fillForm(['contact_phone' => 'abc'])
        ->call('save')
        ->assertHasFormErrors(['contact_phone']);

    expect($event->fresh()->contact_phone)->toBe('+49301234567');
});
