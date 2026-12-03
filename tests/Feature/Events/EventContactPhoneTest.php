<?php

use App\Livewire\Events\CreateEvent;
use App\Livewire\Events\EventDetail;
use App\Livewire\Events\ManageEvent;
use App\Models\Event;
use App\Models\User;
use App\Support\PhoneNumber;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

/*
 * M086 / S06 / T02 — Event contact phone, Germany-first (D356, D364; R117, R122).
 *
 * The event forms accept a phone number the way a German organizer types it
 * and store one canonical E.164 value; the event page shows a readable,
 * tappable number and never the stored string.
 */

dataset('german phone forms', [
    'national mobile' => ['0151 23456789', '+4915123456789'],
    'national landline' => ['030 1234567', '+49301234567'],
    'international' => ['+49 151 23456789', '+4915123456789'],
    '0049 prefix' => ['0049 151 23456789', '+4915123456789'],
    '(0) convention' => ['+49 (0)30 1234567', '+49301234567'],
    'stored E.164' => ['+49301234567', '+49301234567'],
]);

describe('event contact phone', function () {
    // ── Create ─────────────────────────────────────────

    it('stores every form of a German number as the same E.164 when an organizer creates an event', function (string $input, string $e164) {
        $organizer = contactPhoneOrganizer();
        actingAs($organizer);

        Livewire::test(CreateEvent::class)
            ->set('step', 4)
            ->set('name', 'Phone Event')
            ->set('contact_phone', $input)
            ->call('create')
            ->assertHasNoErrors()
            ->assertRedirect();

        expect(Event::query()->where('organizer_id', $organizer->id)->value('contact_phone'))->toBe($e164);
    })->with('german phone forms');

    // ── Edit ───────────────────────────────────────────

    it('stores every form of a German number as the same E.164 when an organizer edits an event', function (string $input, string $e164) {
        $organizer = contactPhoneOrganizer();
        $event = Event::factory()->create(['organizer_id' => $organizer->id]);
        actingAs($organizer);

        Livewire::test(ManageEvent::class, ['slug' => $event->slug])
            ->set('contact_phone', $input)
            ->call('save')
            ->assertHasNoErrors();

        expect($event->fresh()->contact_phone)->toBe($e164);
    })->with('german phone forms');

    // ── Foreign numbers ────────────────────────────────

    it('stores a foreign number and shows it in international form', function (string $input, string $e164, string $shown) {
        $organizer = contactPhoneOrganizer();
        actingAs($organizer);

        Livewire::test(CreateEvent::class)
            ->set('step', 4)
            ->set('name', 'Phone Event')
            ->set('contact_phone', $input)
            ->call('create')
            ->assertHasNoErrors();

        $event = Event::query()->where('organizer_id', $organizer->id)->firstOrFail();

        expect($event->contact_phone)->toBe($e164)
            ->and($event->contactPhoneFormatted())->toBe($shown);
    })->with([
        'Austrian' => ['+43 1 234567', '+431234567', '+43 1 234567'],
        'Swiss' => ['+41 44 1234567', '+41441234567', '+41 44 123 45 67'],
    ]);

    // ── Refusal ────────────────────────────────────────

    it('refuses input that is not a phone number, shows the message and creates no event', function (string $input) {
        $organizer = contactPhoneOrganizer();
        actingAs($organizer);

        Livewire::test(CreateEvent::class)
            ->set('step', 4)
            ->set('name', 'Phone Event')
            ->set('contact_phone', $input)
            ->call('create')
            ->assertHasErrors(['contact_phone'])
            ->assertSee(__('events.error_enter_a_valid_phone_number', [], 'en'));

        expect(Event::query()->where('organizer_id', $organizer->id)->doesntExist())->toBeTrue();
    })->with([
        'letters' => ['abc'],
        'digits with letters the library would read as keypad digits' => ['030-abc'],
        'too short' => ['123'],
        'unassigned country code' => ['+999 1234567'],
        'prose' => ['call the front desk'],
    ]);

    it('refuses input that is not a phone number on edit, shows the message and keeps the stored number', function () {
        $organizer = contactPhoneOrganizer();
        $event = Event::factory()->create(['organizer_id' => $organizer->id, 'contact_phone' => '030 1234567']);
        actingAs($organizer);

        Livewire::test(ManageEvent::class, ['slug' => $event->slug])
            ->set('activeTab', 'rules')
            ->set('contact_phone', 'abc')
            ->call('save')
            ->assertHasErrors(['contact_phone'])
            ->assertSee(__('events.error_enter_a_valid_phone_number', [], 'en'));

        expect($event->fresh()->contact_phone)->toBe('+49301234567');
    });

    // ── Event page ─────────────────────────────────────

    it('shows the contact phone on the event page as a tel link with a readable number, never the stored string', function () {
        $event = Event::factory()->create([
            'contact_phone' => '+49301234567',
            'is_public' => true,
            'status' => 'registration_open',
        ]);

        $html = Livewire::test(EventDetail::class, ['slug' => $event->slug])->html();

        expect($html)->toContain('href="tel:+49301234567"')
            ->toContain('>030 1234567</a>')
            ->not->toContain('>+49301234567<');
    });

    it('shows a number stored before E.164 storage in readable form', function () {
        $event = Event::factory()->create([
            'is_public' => true,
            'status' => 'registration_open',
        ]);

        // Rows written before E.164 storage hold free text; the query builder
        // write bypasses the model mutator, as those rows did.
        Event::query()->whereKey($event->id)->update(['contact_phone' => '+49 (0)30 1234567']);

        $html = Livewire::test(EventDetail::class, ['slug' => $event->slug])->html();

        expect($html)->toContain('href="tel:+49301234567"')
            ->toContain('>030 1234567</a>')
            ->not->toContain('+49 (0)30 1234567');
    });

    it('shows no phone line when the stored value is not a number', function () {
        $event = Event::factory()->create([
            'is_public' => true,
            'status' => 'registration_open',
        ]);

        Event::query()->whereKey($event->id)->update(['contact_phone' => 'call the front desk']);

        $html = Livewire::test(EventDetail::class, ['slug' => $event->slug])->html();

        expect($html)->not->toContain('call the front desk')
            ->not->toContain('tel:');
    });

    // ── Placeholder ────────────────────────────────────

    it('offers a German example number as the placeholder on both forms', function () {
        $organizer = contactPhoneOrganizer();
        $event = Event::factory()->create(['organizer_id' => $organizer->id]);
        actingAs($organizer);

        $example = PhoneNumber::example('DE');

        $createForm = Livewire::test(CreateEvent::class)->set('step', 4)->html();
        $manageForm = Livewire::test(ManageEvent::class, ['slug' => $event->slug])->set('activeTab', 'rules')->html();

        foreach ([$createForm, $manageForm] as $html) {
            expect($html)->toContain('type="tel"')
                ->toContain('autocomplete="tel"')
                ->toContain('placeholder="'.$example.'"');
        }

        expect(PhoneNumber::normalize($example))->toStartWith('+49');
    });
});

// ── Helpers ──────────────────────────────────────────────

/**
 * An organizer who may create and edit events.
 */
function contactPhoneOrganizer(): User
{
    seedPermissions();

    $user = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
    $user->givePermissionTo('create event');

    return $user;
}
