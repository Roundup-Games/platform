<?php

use App\Livewire\Events\EventDetail;
use App\Livewire\Events\ManageEvent;
use App\Livewire\Events\ManageRegistrations;
use App\Livewire\Events\RegisterForEvent;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\Location;
use App\Models\User;
use App\Notifications\EventCoOrganizerAdded;
use App\Services\EventDelegationService;
use App\Services\VenueIntakeService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\Traits\CapturesLogRecords;

use function Pest\Laravel\actingAs;

uses(CapturesLogRecords::class);

// ── Ticket Price Configuration ────────────────────────

describe('Ticket Price Configuration', function () {
    it('shows the ticket payment section only when the individual fee is greater than zero, without exposing a price id input', function () {
        $organizer = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);

        $paidEvent = Event::factory()->create([
            'organizer_id' => $organizer->id,
            'individual_registration_fee' => 5000,
        ]);
        $freeEvent = Event::factory()->create([
            'organizer_id' => $organizer->id,
            'individual_registration_fee' => 0,
        ]);

        actingAs($organizer);
        Livewire\Livewire::test(ManageEvent::class, ['slug' => $paidEvent->slug])
            ->set('activeTab', 'registration')
            ->assertSee(__('events.content_ticket_payment', [], 'en'))
            // The price id itself is admin-side (Filament) configuration now
            ->assertDontSee('Paddle Price ID')
            ->assertDontSee('pri_');

        Livewire\Livewire::test(ManageEvent::class, ['slug' => $freeEvent->slug])
            ->set('activeTab', 'registration')
            ->assertDontSee(__('events.content_ticket_payment', [], 'en'));
    });

    it('shows the configured status when an admin has connected a payment product', function () {
        $organizer = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $event = Event::factory()->create([
            'organizer_id' => $organizer->id,
            'individual_registration_fee' => 5000,
            'metadata' => ['paddle_price_id' => 'pri_event_ticket'],
        ]);

        actingAs($organizer);
        Livewire\Livewire::test(ManageEvent::class, ['slug' => $event->slug])
            ->set('activeTab', 'registration')
            ->assertSee(__('events.content_ticket_payment_configured', [], 'en'))
            ->assertDontSee(__('events.content_missing_paddle_price_id_hint', [], 'en'));
    });

    it('keeps organizer saves away from the admin-configured paddle price id', function () {
        $organizer = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $event = Event::factory()->create([
            'organizer_id' => $organizer->id,
            'individual_registration_fee' => 5000,
            'metadata' => ['source' => 'import', 'paddle_price_id' => 'pri_event_ticket'],
        ]);

        actingAs($organizer);
        Livewire\Livewire::test(ManageEvent::class, ['slug' => $event->slug])
            ->set('activeTab', 'registration')
            ->set('individual_registration_fee', '12.50')
            ->call('save')
            ->assertHasNoErrors();

        $event->refresh();
        // The EUR fee edit persists as cents; the admin-configured payment
        // product and unrelated metadata are untouched by the organizer save.
        expect($event->individual_registration_fee)->toBe(1250)
            ->and($event->metadata)->toBe(['source' => 'import', 'paddle_price_id' => 'pri_event_ticket'])
            ->and($event->paddle_price_id)->toBe('pri_event_ticket');
    });

    it('warns about manual-payment registrations when a fee is set without a price id', function () {
        $organizer = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $event = Event::factory()->create([
            'organizer_id' => $organizer->id,
            'individual_registration_fee' => 5000,
        ]);

        actingAs($organizer);
        Livewire\Livewire::test(ManageEvent::class, ['slug' => $event->slug])
            ->set('activeTab', 'registration')
            ->assertSee(__('events.content_missing_paddle_price_id_hint', [], 'en'));
    });

    it('rejects a non-numeric or negative fee on save', function ($badFee) {
        $organizer = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $event = Event::factory()->create([
            'organizer_id' => $organizer->id,
            'individual_registration_fee' => 0,
        ]);

        actingAs($organizer);
        Livewire\Livewire::test(ManageEvent::class, ['slug' => $event->slug])
            ->set('individual_registration_fee', $badFee)
            ->call('save')
            ->assertHasErrors('individual_registration_fee');

        // The rejected value never reaches the database
        expect($event->refresh()->individual_registration_fee)->toBe(0);
    })->with([
        'not numeric' => ['twelve fifty'],
        'negative' => ['-5.00'],
    ]);

    it('writes and clears the price id through the model mutator merging into existing metadata', function () {
        $event = Event::factory()->create([
            'individual_registration_fee' => 100,
            'metadata' => ['source' => 'import'],
        ]);

        $event->paddle_price_id = 'pri_model_roundtrip';
        $event->save();

        $event->refresh();
        expect($event->metadata)->toBe(['source' => 'import', 'paddle_price_id' => 'pri_model_roundtrip'])
            ->and($event->paddle_price_id)->toBe('pri_model_roundtrip');

        $event->paddle_price_id = null;
        $event->save();

        $event->refresh();
        expect($event->metadata)->toBe(['source' => 'import'])
            ->and($event->paddle_price_id)->toBeNull();
    });
});

// ── Registration Window Enforcement ───────────────────

describe('Registration Window Enforcement', function () {
    it('blocks registration when registration_closes_at is in the past', function () {
        $user = User::factory()->create(['profile_complete' => true]);
        $event = Event::factory()->create([
            'status' => 'registration_open',
            'registration_opens_at' => now()->subDays(7),
            'registration_closes_at' => now()->subDay(),
            'is_public' => true,
            'individual_registration_fee' => 0,
        ]);

        actingAs($user);
        Livewire\Livewire::test(RegisterForEvent::class, ['slug' => $event->slug])
            ->assertRedirect(route('events.detail', ['slug' => $event->slug]));
    });

    it('blocks registration when registration_opens_at is in the future', function () {
        $user = User::factory()->create(['profile_complete' => true]);
        $event = Event::factory()->create([
            'status' => 'registration_open',
            'registration_opens_at' => now()->addDays(7),
            'registration_closes_at' => now()->addDays(30),
            'is_public' => true,
            'individual_registration_fee' => 0,
        ]);

        actingAs($user);
        Livewire\Livewire::test(RegisterForEvent::class, ['slug' => $event->slug])
            ->assertRedirect(route('events.detail', ['slug' => $event->slug]));
    });

    it('allows registration when window is currently open', function () {
        $user = User::factory()->create(['profile_complete' => true]);
        $event = Event::factory()->create([
            'status' => 'registration_open',
            'registration_opens_at' => now()->subDay(),
            'registration_closes_at' => now()->addDays(7),
            'is_public' => true,
            'individual_registration_fee' => 0,
        ]);

        actingAs($user);
        Livewire\Livewire::test(RegisterForEvent::class, ['slug' => $event->slug])
            ->assertOk()
            ->assertSee(__('events.action_register_for_event', [], 'en'));
    });
});

// ── Capacity Enforcement ──────────────────────────────

describe('Capacity Enforcement', function () {
    it('counts all registrations toward capacity including cancelled', function () {
        $organizer = User::factory()->create();
        $event = Event::factory()->create([
            'status' => 'registration_open',
            'registration_opens_at' => now()->subDay(),
            'registration_closes_at' => now()->addDays(7),
            'is_public' => true,
            'max_participants' => 1,
            'individual_registration_fee' => 0,
            'organizer_id' => $organizer->id,
        ]);

        // Even a cancelled registration counts toward capacity in hasCapacity()
        EventRegistration::factory()->cancelled()->create([
            'event_id' => $event->id,
        ]);

        $user = User::factory()->create(['profile_complete' => true]);
        actingAs($user);
        Livewire\Livewire::test(RegisterForEvent::class, ['slug' => $event->slug])
            ->call('register')
            ->assertRedirect(route('events.detail', ['slug' => $event->slug]));

        $this->assertDatabaseCount('event_registrations', 1);
    });
});

// ── Early Bird Pricing ────────────────────────────────

describe('Early Bird Pricing', function () {
    it('applies early bird discount to the individual registration fee', function () {
        $user = User::factory()->create(['profile_complete' => true]);
        $event = Event::factory()->create([
            'status' => 'registration_open',
            'registration_opens_at' => now()->subDay(),
            'registration_closes_at' => now()->addDays(7),
            'is_public' => true,
            'individual_registration_fee' => 20000, // $200.00
            'early_bird_discount' => 5000, // $50.00
            'early_bird_deadline' => now()->addDays(3),
        ]);

        actingAs($user);
        Livewire\Livewire::test(RegisterForEvent::class, ['slug' => $event->slug])
            ->assertSee(__('billing.content_early_bird_discount', [], 'en'))
            ->assertSee('-'.format_currency(5000))
            ->assertSee(format_currency(15000));
    });

    it('does not show early bird when required fields are missing', function ($override) {
        $user = User::factory()->create(['profile_complete' => true]);
        $event = Event::factory()->create(array_merge([
            'status' => 'registration_open',
            'registration_opens_at' => now()->subDay(),
            'registration_closes_at' => now()->addDays(7),
            'is_public' => true,
            'individual_registration_fee' => 5000,
            'early_bird_discount' => 1000,
            'early_bird_deadline' => now()->addDays(3),
        ], $override));

        actingAs($user);
        Livewire\Livewire::test(RegisterForEvent::class, ['slug' => $event->slug])
            ->assertDontSee(__('billing.content_early_bird_discount', [], 'en'));
    })->with([
        'no deadline' => [['early_bird_deadline' => null]],
        'no discount' => [['early_bird_discount' => null]],
    ]);
});

// ── Registration with Notes ───────────────────────────

describe('Registration with Notes', function () {
    it('stores notes with individual registration', function () {
        $user = User::factory()->create(['profile_complete' => true]);
        $event = Event::factory()->create([
            'status' => 'registration_open',
            'registration_opens_at' => now()->subDay(),
            'registration_closes_at' => now()->addDays(7),
            'is_public' => true,
            'individual_registration_fee' => 0,
        ]);

        actingAs($user);
        Livewire\Livewire::test(RegisterForEvent::class, ['slug' => $event->slug])
            ->set('notes', 'I need a vegetarian meal')
            ->call('register');

        $this->assertDatabaseHas('event_registrations', [
            'event_id' => $event->id,
            'user_id' => $user->id,
            'notes' => 'I need a vegetarian meal',
        ]);
    });
});

// ── Organizer Event Status Transitions ────────────────

describe('Organizer Event Status Transitions', function () {
    it('saves schedule as array from newline-separated text', function () {
        $user = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $event = Event::factory()->create([
            'organizer_id' => $user->id,
            'schedule' => null,
            'country' => 'US',
        ]);

        actingAs($user);
        Livewire\Livewire::test(ManageEvent::class, ['slug' => $event->slug])
            ->set('activeTab', 'rules')
            ->set('schedule', "9:00 AM Check-in\n10:00 AM Matches\n12:00 PM Lunch")
            ->call('save');

        $event->refresh();
        expect($event->schedule)->toHaveCount(3);
        expect($event->schedule[0])->toBe('9:00 AM Check-in');
    });
});

// ── Manage Registrations Edge Cases ───────────────────

describe('Manage Registrations Edge Cases', function () {
    it('shows payment counts in management view', function () {
        $organizer = User::factory()->create(['profile_complete' => true]);
        $event = Event::factory()->create(['organizer_id' => $organizer->id]);

        EventRegistration::factory()->paid()->create(['event_id' => $event->id]);
        EventRegistration::factory()->free()->create(['event_id' => $event->id]);
        EventRegistration::factory()->pending()->create(['event_id' => $event->id]);

        actingAs($organizer);
        $component = Livewire\Livewire::test(ManageRegistrations::class, ['slug' => $event->slug]);

        $paymentCounts = $component->instance()->paymentCounts;
        expect($paymentCounts['paid'])->toBe(1);
        expect($paymentCounts['not_required'])->toBe(1);
        expect($paymentCounts['pending'])->toBe(1);
    });
});

// ── Event Detail Window Display ───────────────────────

describe('Event Detail Window Display', function () {
    it('shows registration closed message when window has expired', function () {
        $event = Event::factory()->create([
            'name' => ['en' => 'Closed Window Event'],
            'is_public' => true,
            'status' => 'registration_closed',
            'registration_opens_at' => now()->subDays(14),
            'registration_closes_at' => now()->subDay(),
        ]);

        Livewire\Livewire::test(EventDetail::class, ['slug' => $event->slug])
            ->assertSee(__('events.content_registration_closed', [], 'en'));
    });

    it('shows near capacity warning when event is 90%+ full', function () {
        $organizer = User::factory()->create();
        $event = Event::factory()->create([
            'name' => ['en' => 'Near Full Event'],
            'is_public' => true,
            'status' => 'registration_open',
            'max_participants' => 10,
            'organizer_id' => $organizer->id,
        ]);

        // Create 9 registrations (90%)
        for ($i = 0; $i < 9; $i++) {
            EventRegistration::create([
                'event_id' => $event->id,
                'user_id' => User::factory()->create()->id,
                'status' => 'confirmed',
                'payment_status' => 'paid',
            ]);
        }

        Livewire\Livewire::test(EventDetail::class, ['slug' => $event->slug])
            ->assertSee('9/10')
            ->assertSee(__('common.content_nearly_full'));
    });
});

// ── Duplicate Registration Edge Cases ─────────────────

describe('Duplicate Registration Edge Cases', function () {
    it('allows re-registration after cancellation', function () {
        $user = User::factory()->create(['profile_complete' => true]);
        $event = Event::factory()->create([
            'status' => 'registration_open',
            'registration_opens_at' => now()->subDay(),
            'registration_closes_at' => now()->addDays(7),
            'is_public' => true,
            'individual_registration_fee' => 0,
        ]);

        // Create a cancelled registration
        EventRegistration::factory()->cancelled()->create([
            'event_id' => $event->id,
            'user_id' => $user->id,
        ]);

        actingAs($user);
        Livewire\Livewire::test(RegisterForEvent::class, ['slug' => $event->slug])
            ->call('register');

        // New confirmed registration should be created
        $this->assertDatabaseHas('event_registrations', [
            'event_id' => $event->id,
            'user_id' => $user->id,
            'status' => 'confirmed',
        ]);
    });

    it('prevents duplicate with existing pending registration', function () {
        $user = User::factory()->create(['profile_complete' => true]);
        $event = Event::factory()->create([
            'status' => 'registration_open',
            'registration_opens_at' => now()->subDay(),
            'registration_closes_at' => now()->addDays(7),
            'is_public' => true,
            'individual_registration_fee' => 0,
        ]);

        EventRegistration::factory()->pending()->create([
            'event_id' => $event->id,
            'user_id' => $user->id,
        ]);

        actingAs($user);
        Livewire\Livewire::test(RegisterForEvent::class, ['slug' => $event->slug])
            ->call('register')
            ->assertRedirect(route('events.detail', ['slug' => $event->slug]));

        $this->assertDatabaseCount('event_registrations', 1);
    });
});

// ── Co-Organizer Team Tab (M063/S04) ─────────────────

describe('Co-organizer team tab', function () {
    beforeEach(function () {
        seedRoles();

        $this->organizer = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $this->event = Event::factory()->create(['organizer_id' => $this->organizer->id]);
    });

    it('shows the team tab with delegation-framed empty state and invite field', function () {
        actingAs($this->organizer);
        Livewire\Livewire::test(ManageEvent::class, ['slug' => $this->event->slug])
            ->set('activeTab', 'team')
            ->assertSee(__('events.content_co_organizers'))
            ->assertSee(__('events.content_no_co_organizers_yet'))
            ->assertSee(__('events.field_co_organizer_invite'));
    });

    it('invites a co-organizer by email, grants scoped access, and notifies them exactly once', function () {
        $coOrganizer = User::factory()->create(['profile_complete' => true]);
        Notification::fake();

        actingAs($this->organizer);
        Livewire\Livewire::test(ManageEvent::class, ['slug' => $this->event->slug])
            ->set('activeTab', 'team')
            ->set('coOrganizerInvite', $coOrganizer->email)
            ->call('inviteCoOrganizer')
            ->assertHasNoErrors()
            ->assertSee($coOrganizer->name);

        Notification::assertSentTo($coOrganizer, EventCoOrganizerAdded::class, 1);
        Notification::assertNotSentTo($this->organizer, EventCoOrganizerAdded::class);

        $roleId = Role::where('name', 'Event Admin')->whereNull('team_id')->value('id');
        $this->assertDatabaseHas('model_has_roles', [
            'role_id' => $roleId,
            'team_id' => $this->event->id,
            'model_type' => (new User)->getMorphClass(),
            'model_id' => $coOrganizer->id,
        ]);

        // Grant stamps the pivot's granted-at for the Team tab listing
        expect(DB::table('model_has_roles')
            ->where('model_id', $coOrganizer->id)
            ->where('team_id', $this->event->id)
            ->whereNotNull('created_at')
            ->exists())->toBeTrue()
            ->and(app(EventDelegationService::class)
                ->coOrganizers($this->event)
                ->firstWhere('id', $coOrganizer->id)
                ->granted_at)->not->toBeNull();
    });

    it('resolves invite input by username (profile slug)', function () {
        $coOrganizer = User::factory()->create(['profile_complete' => true, 'slug' => 'co-org-handle']);
        Notification::fake();

        actingAs($this->organizer);
        Livewire\Livewire::test(ManageEvent::class, ['slug' => $this->event->slug])
            ->set('activeTab', 'team')
            ->set('coOrganizerInvite', 'co-org-handle')
            ->call('inviteCoOrganizer')
            ->assertHasNoErrors();

        expect($coOrganizer->fresh()->can('update', $this->event))->toBeTrue();
    });

    it('rejects an unknown username or email with no assignment', function () {
        actingAs($this->organizer);
        Livewire\Livewire::test(ManageEvent::class, ['slug' => $this->event->slug])
            ->set('coOrganizerInvite', 'nobody@nowhere.test')
            ->call('inviteCoOrganizer')
            ->assertHasErrors('coOrganizerInvite');

        $this->assertDatabaseCount('model_has_roles', 0);
    });

    it('rejects an empty invite input', function () {
        actingAs($this->organizer);
        Livewire\Livewire::test(ManageEvent::class, ['slug' => $this->event->slug])
            ->set('coOrganizerInvite', '   ')
            ->call('inviteCoOrganizer')
            ->assertHasErrors('coOrganizerInvite');
    });

    it('rejects a disabled account', function () {
        $disabled = User::factory()->create(['is_disabled' => true, 'disabled_at' => now()]);

        actingAs($this->organizer);
        Livewire\Livewire::test(ManageEvent::class, ['slug' => $this->event->slug])
            ->set('coOrganizerInvite', $disabled->email)
            ->call('inviteCoOrganizer')
            ->assertHasErrors('coOrganizerInvite');

        expect(DB::table('model_has_roles')->where('model_id', $disabled->id)->where('team_id', $this->event->id)->exists())->toBeFalse();
    });

    it('rejects inviting the organizer themselves', function () {
        actingAs($this->organizer);
        Livewire\Livewire::test(ManageEvent::class, ['slug' => $this->event->slug])
            ->set('coOrganizerInvite', $this->organizer->email)
            ->call('inviteCoOrganizer')
            ->assertHasErrors('coOrganizerInvite');

        $this->assertDatabaseCount('model_has_roles', 0);
    });

    it('rejects an already-delegated co-organizer without re-notifying', function () {
        $coOrganizer = User::factory()->create(['profile_complete' => true]);
        app(EventDelegationService::class)->grantCoOrganizer($this->event, $coOrganizer, $this->organizer);

        Notification::fake();
        actingAs($this->organizer);
        Livewire\Livewire::test(ManageEvent::class, ['slug' => $this->event->slug])
            ->set('coOrganizerInvite', $coOrganizer->email)
            ->call('inviteCoOrganizer')
            ->assertHasErrors('coOrganizerInvite');

        Notification::assertNotSentTo($coOrganizer, EventCoOrganizerAdded::class);
    });

    it('revokes a co-organizer from the team tab and cuts access immediately', function () {
        $coOrganizer = User::factory()->create(['profile_complete' => true]);
        app(EventDelegationService::class)->grantCoOrganizer($this->event, $coOrganizer, $this->organizer);
        expect($coOrganizer->can('update', $this->event))->toBeTrue();

        actingAs($this->organizer);
        Livewire\Livewire::test(ManageEvent::class, ['slug' => $this->event->slug])
            ->set('activeTab', 'team')
            ->assertSee($coOrganizer->name)
            ->call('revokeCoOrganizer', $coOrganizer->id);

        // The scoped assignment is purged and access is cut immediately
        expect(DB::table('model_has_roles')
            ->where('model_id', $coOrganizer->id)
            ->where('team_id', $this->event->id)
            ->exists())->toBeFalse()
            ->and($coOrganizer->fresh()->can('update', $this->event))->toBeFalse();
    });

    it('lets a newly granted co-organizer open the manage surface through the existing update policy', function () {
        $coOrganizer = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        app(EventDelegationService::class)->grantCoOrganizer($this->event, $coOrganizer, $this->organizer);

        actingAs($coOrganizer);
        Livewire\Livewire::test(ManageEvent::class, ['slug' => $this->event->slug])
            ->set('activeTab', 'team')
            ->assertOk();
    });

    it('refuses a delegation attempt by a co-organizer: no cascade', function () {
        $coOrganizer = User::factory()->create(['profile_complete' => true]);
        $stranger = User::factory()->create(['profile_complete' => true]);
        app(EventDelegationService::class)->grantCoOrganizer($this->event, $coOrganizer, $this->organizer);

        actingAs($coOrganizer);
        Livewire\Livewire::test(ManageEvent::class, ['slug' => $this->event->slug])
            ->set('coOrganizerInvite', $stranger->email)
            ->call('inviteCoOrganizer')
            ->assertHasErrors('coOrganizerInvite');

        expect(DB::table('model_has_roles')->where('model_id', $stranger->id)->where('team_id', $this->event->id)->exists())->toBeFalse();
    });
});

// ── ManageEvent — place chosen in the picker (M086/S06-T03) ───
//
// The venue tab embeds the events VenuePicker. A place that does not exist
// yet is created only when the edit is saved, through VenueIntakeService, and
// the free-text venue columns follow it; with no place the organizer's own
// text is saved and location_id is cleared. One Http::fake callback per test.

/**
 * Fail the test on any request at all.
 */
function eventManagementFakeNothing(): void
{
    Http::fake(function (HttpRequest $request) {
        throw new RuntimeException('The save must stay offline (still requested: '.$request->method().' '.$request->uri().')');
    });
}

/**
 * The café candidate the picker hands the form for the host's choice: OSM
 * node 240109033 (amenity/cafe), Torstraße 1, Berlin.
 *
 * @return array<string, mixed>
 */
function eventManagementCafeCandidate(): array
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
 * Answer the hub link's /reverse lookups with no city-level result, and
 * refuse any other request. A place created from a candidate has
 * coordinates, so the intake asks the geocoder for its hub; this answer
 * leaves the place saved without one, so the pin stays on the venue row and
 * nothing is written to the city registry.
 */
function eventManagementFakeHubless(): void
{
    Http::fake(function (HttpRequest $request) {
        if (str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/reverse')) {
            return Http::response(['error' => 'Unable to geocode'], 200);
        }

        throw new RuntimeException('Unexpected request while saving a place (still requested: '.$request->method().' '.$request->uri().')');
    });
}

describe('ManageEvent — place chosen in the picker', function () {
    it('stores a chosen stored venue and derives the venue text from it', function () {
        eventManagementFakeNothing();
        $organizer = eventTestOrganizer();
        $event = Event::factory()->create([
            'organizer_id' => $organizer->id,
            'venue_name' => 'Typed Hall',
            'city' => 'Austin',
        ]);
        $venue = Location::factory()->create([
            'name' => 'Board Cafe',
            'address' => 'Torstraße 1',
            'city' => 'Berlin',
            'postal_code' => '10119',
            'country' => 'DEU',
        ]);

        Livewire\Livewire::actingAs($organizer)->test(ManageEvent::class, ['slug' => $event->slug])
            ->assertSet('location_id', null)
            ->set('activeTab', 'venue')
            ->dispatch('place-selected', candidateKey: null, label: 'Board Cafe', isVenue: true, locationId: $venue->id, address: null)
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('saved', true);

        expect($event->refresh()->location_id)->toBe($venue->id)
            ->and($event->venue_name)->toBe('Board Cafe')
            ->and($event->venue_address)->toBe('Torstraße 1')
            ->and($event->city)->toBe('Berlin')
            ->and($event->postal_code)->toBe('10119')
            ->and($event->country)->toBe('DEU');
        Http::assertNothingSent();
    });

    it('shows the venue tab with the place the event already has, and read-only inputs', function () {
        $organizer = eventTestOrganizer();
        $venue = Location::factory()->create(['name' => 'Board Cafe', 'city' => 'Berlin']);
        $event = Event::factory()->create([
            'organizer_id' => $organizer->id,
            'location_id' => $venue->id,
            'venue_name' => 'Board Cafe',
            'city' => 'Berlin',
        ]);

        $html = Livewire\Livewire::actingAs($organizer)
            ->test(ManageEvent::class, ['slug' => $event->slug])
            ->set('activeTab', 'venue')
            ->assertSet('location_id', $venue->id)
            ->assertSee(__('events.content_venue_follows_place'))
            ->assertSeeHtml('<details class="group">')
            ->html();

        expect((bool) preg_match('/<input\b[^>]*\bid="event-venue-name"[^>]*\breadonly/', $html))->toBeTrue();
    });

    it('creates a new place once at save, and a repeated save reuses the row', function () {
        eventManagementFakeNothing();
        $organizer = eventTestOrganizer();
        $event = Event::factory()->create(['organizer_id' => $organizer->id, 'venue_name' => 'Typed Hall']);
        // The geocoder found nothing: the typed name becomes a place without coordinates.
        $key = app(VenueIntakeService::class)->storeCandidates([], $organizer->getKey());
        $locations = Location::withoutGlobalScope('unmerged')->count();

        $component = Livewire\Livewire::actingAs($organizer)
            ->test(ManageEvent::class, ['slug' => $event->slug])
            ->set('activeTab', 'venue')
            ->set('pending_place_key', $key)
            ->set('pending_place_name', 'My Spot')
            ->set('pending_place_address', '12 Side St, Berlin')
            ->call('save')
            ->assertHasNoErrors()
            // The key became a row: the form carries the row id now.
            ->assertSet('pending_place_key', null);

        $place = Location::where('name', 'My Spot')->firstOrFail();

        expect(Location::withoutGlobalScope('unmerged')->count())->toBe($locations + 1)
            ->and($place->latitude)->toBeNull()
            ->and($place->source)->toBe('venue')
            ->and($event->refresh()->location_id)->toBe($place->getKey())
            ->and($event->venue_name)->toBe('My Spot')
            // The typed city is kept apart from the street, as a candidate would carry it.
            ->and($event->venue_address)->toBe('12 Side St')
            ->and($event->city)->toBe('Berlin');

        // Saving again without touching the picker creates nothing more.
        $component->call('save')->assertHasNoErrors();

        expect(Location::withoutGlobalScope('unmerged')->count())->toBe($locations + 1);
        Http::assertNothingSent();
    });
    it('gives a second organizer the same row for the same typed place instead of a second one', function () {
        eventManagementFakeNothing();
        $first = eventTestOrganizer();
        $second = eventTestOrganizer();
        $eventA = Event::factory()->create(['organizer_id' => $first->id, 'venue_name' => 'Typed Hall']);
        $eventB = Event::factory()->create(['organizer_id' => $second->id, 'venue_name' => 'Typed Hall']);
        $locations = Location::withoutGlobalScope('unmerged')->count();

        // Each organizer's form carries its own key for the same typed place.
        foreach ([[$first, $eventA], [$second, $eventB]] as [$organizer, $event]) {
            $key = app(VenueIntakeService::class)->storeCandidates([], $organizer->getKey());

            Livewire\Livewire::actingAs($organizer)
                ->test(ManageEvent::class, ['slug' => $event->slug])
                ->set('activeTab', 'venue')
                ->set('pending_place_key', $key)
                ->set('pending_place_name', 'My Spot')
                ->set('pending_place_address', '12 Side St, Berlin')
                ->call('save')
                ->assertHasNoErrors();
        }

        $place = Location::where('name', 'My Spot')->firstOrFail();

        expect(Location::withoutGlobalScope('unmerged')->count())->toBe($locations + 1)
            ->and($eventA->refresh()->location_id)->toBe($place->getKey())
            ->and($eventB->refresh()->location_id)->toBe($place->getKey());
        Http::assertNothingSent();
    });

    it('gives a second organizer the same row for the same candidate, found by its identity, and logs no second creation', function () {
        eventManagementFakeHubless();
        $this->captureLogRecords();
        $first = eventTestOrganizer();
        $second = eventTestOrganizer();
        $eventA = Event::factory()->create(['organizer_id' => $first->id, 'venue_name' => 'Typed Hall']);
        $eventB = Event::factory()->create(['organizer_id' => $second->id, 'venue_name' => 'Typed Hall']);
        $locations = Location::withoutGlobalScope('unmerged')->count();

        // Each organizer's form carries its own key for the same candidate.
        foreach ([[$first, $eventA], [$second, $eventB]] as [$organizer, $event]) {
            $key = app(VenueIntakeService::class)->storeCandidates([eventManagementCafeCandidate()], $organizer->getKey());

            Livewire\Livewire::actingAs($organizer)
                ->test(ManageEvent::class, ['slug' => $event->slug])
                ->set('activeTab', 'venue')
                ->set('pending_place_key', $key)
                ->set('pending_place_name', 'Café Berlin')
                ->call('save')
                ->assertHasNoErrors();
        }

        $place = Location::withoutGlobalScope('unmerged')->where('osm_id', 240109033)->firstOrFail();
        $intakeLines = array_values(array_filter(
            $this->logRecords(),
            fn (array $record): bool => str_starts_with($record['message'], 'venue_intake.'),
        ));

        expect(Location::withoutGlobalScope('unmerged')->count())->toBe($locations + 1)
            ->and($place->osm_type)->toBe('N')
            ->and($eventA->refresh()->location_id)->toBe($place->getKey())
            ->and($eventB->refresh()->location_id)->toBe($place->getKey());

        // Exactly what the two saves said about the place, in order: the first
        // organizer's created the row, the second found it by its identity.
        expect(array_column($intakeLines, 'message'))->toBe(['venue_intake.created', 'venue_intake.resolved'])
            ->and($intakeLines[0]['context'])->toBe([
                'location_id' => $place->getKey(),
                'user_id' => $first->getKey(),
                'basis' => 'candidate',
                'has_identity' => true,
                'has_coordinates' => true,
            ])
            ->and($intakeLines[1]['context'])->toBe([
                'location_id' => $place->getKey(),
                'user_id' => $second->getKey(),
                'basis' => 'identity',
                'tombstone_id' => null,
                'identity_claimed' => false,
                'coordinates_adopted' => false,
            ]);
    });

    it('keeps the organizer\'s own text with no place, and clears the place when it is removed', function () {
        eventManagementFakeNothing();
        $organizer = eventTestOrganizer();
        $venue = Location::factory()->create(['name' => 'Board Cafe', 'city' => 'Berlin']);
        $event = Event::factory()->create([
            'organizer_id' => $organizer->id,
            'location_id' => $venue->id,
            'venue_name' => 'Board Cafe',
            'city' => 'Berlin',
        ]);

        Livewire\Livewire::actingAs($organizer)->test(ManageEvent::class, ['slug' => $event->slug])
            ->set('activeTab', 'venue')
            ->dispatch('location-removed')
            ->assertSet('location_id', null)
            ->set('venue_name', 'My Spot')
            ->set('city', 'Austin')
            ->call('save')
            ->assertHasNoErrors();

        expect($event->refresh()->location_id)->toBeNull()
            ->and($event->venue_name)->toBe('My Spot')
            ->and($event->city)->toBe('Austin');
        Http::assertNothingSent();
    });

    it('fails the save with the choose-again message when the key expired, back on the venue tab, and nothing changes', function () {
        eventManagementFakeNothing();
        $organizer = eventTestOrganizer();
        $event = Event::factory()->create(['organizer_id' => $organizer->id, 'venue_name' => 'Typed Hall']);
        $key = app(VenueIntakeService::class)->storeCandidates([], $organizer->getKey());
        $locations = Location::withoutGlobalScope('unmerged')->count();

        // Candidate lists live thirty minutes.
        $this->travel(31)->minutes();

        Livewire\Livewire::actingAs($organizer)->test(ManageEvent::class, ['slug' => $event->slug])
            ->set('activeTab', 'details')
            ->set('pending_place_key', $key)
            ->set('pending_place_name', 'My Spot')
            ->call('save')
            ->assertHasErrors(['location_id'])
            ->assertSet('saved', false)
            // The tabs hide the picker: the organizer is sent back to it.
            ->assertSet('activeTab', 'venue')
            ->assertSee(__('location.error_place_no_longer_available'))
            ->assertSeeHtml('role="alert"')
            ->assertSet('pending_place_key', null)
            ->assertSet('location_id', null);

        expect($event->refresh()->location_id)->toBeNull()
            ->and($event->venue_name)->toBe('Typed Hall')
            ->and(Location::withoutGlobalScope('unmerged')->count())->toBe($locations);
        Http::assertNothingSent();
    });
});
