<?php

use App\Enums\EventStatus;
use App\Enums\EventType;
use App\Livewire\Components\VenuePicker;
use App\Livewire\Events\CreateEvent;
use App\Livewire\Events\EventAnnouncements;
use App\Livewire\Events\ManageEvent;
use App\Models\Event;
use App\Models\EventAnnouncement;
use App\Models\Location;
use App\Models\User;
use App\Services\VenueIntakeService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportTesting\Testable;
use RuntimeException;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

// ── CreateEvent ────────────────────────────────────────

describe('CreateEvent', function () {
    it('redirects guests to login', function () {
        get(route('events.create'))
            ->assertRedirect(route('login'));
    });

    it('requires profile completion', function () {
        $user = User::factory()->create(['profile_complete' => false, 'email_verified_at' => now()]);
        actingAs($user);
        get(route('events.create'))
            ->assertRedirect(route('onboarding.index'));
    });

    it('validates step 1 before advancing', function () {
        seedPermissions();
        $user = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $user->givePermissionTo('create event');

        actingAs($user);
        Livewire\Livewire::test(CreateEvent::class)
            ->set('name', '')
            ->call('nextStep')
            ->assertHasErrors('name');
    });

    it('rejects legacy event types outside the EventType vocabulary', function () {
        seedPermissions();
        $user = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $user->givePermissionTo('create event');

        actingAs($user);

        foreach (['tournament', 'league', 'camp', 'clinic'] as $legacyType) {
            Livewire\Livewire::test(CreateEvent::class)
                ->set('name', 'Legacy Type Event')
                ->set('type', $legacyType)
                ->set('start_date', now()->addDays(14)->format('Y-m-d'))
                ->set('end_date', now()->addDays(16)->format('Y-m-d'))
                ->call('nextStep')
                ->assertHasErrors('type')
                ->assertSet('step', 1);
        }

        foreach (EventType::values() as $validType) {
            Livewire\Livewire::test(CreateEvent::class)
                ->set('name', 'Valid Type Event')
                ->set('type', $validType)
                ->set('start_date', now()->addDays(14)->format('Y-m-d'))
                ->set('end_date', now()->addDays(16)->format('Y-m-d'))
                ->call('nextStep')
                ->assertSet('step', 2);
        }
    });

    it('advances to step 2 with valid basic info', function () {
        seedPermissions();
        $user = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $user->givePermissionTo('create event');

        actingAs($user);
        Livewire\Livewire::test(CreateEvent::class)
            ->set('name', 'Weekly Game Day')
            ->set('type', 'game_day')
            ->set('start_date', now()->addDays(14)->format('Y-m-d'))
            ->set('end_date', now()->addDays(16)->format('Y-m-d'))
            ->call('nextStep')
            ->assertSet('step', 2);
    });

    it('validates intermediate steps before skipping ahead', function () {
        seedPermissions();
        $user = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $user->givePermissionTo('create event');

        actingAs($user);
        Livewire\Livewire::test(CreateEvent::class)
            ->set('name', '')
            ->call('goToStep', 3)
            ->assertHasErrors('name')
            ->assertSet('step', 1);
    });

    it('rejects a negative or zero max participant count', function () {
        seedPermissions();
        $user = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $user->givePermissionTo('create event');

        actingAs($user);
        Livewire\Livewire::test(CreateEvent::class)
            ->set('name', 'Capacity Event')
            ->set('type', 'game_day')
            ->set('start_date', now()->addDays(14)->format('Y-m-d'))
            ->set('end_date', now()->addDays(16)->format('Y-m-d'))
            ->call('nextStep')
            ->set('step', 3)
            ->set('max_participants', 0)
            ->call('nextStep')
            ->assertHasErrors('max_participants');
    });

    it('creates an event with capacity and fee settings and redirects', function () {
        seedPermissions();
        $user = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $user->givePermissionTo('create event');

        actingAs($user);

        $startDate = now()->addDays(14)->format('Y-m-d');
        $endDate = now()->addDays(16)->format('Y-m-d');

        Livewire\Livewire::test(CreateEvent::class)
            ->set('step', 4)
            ->set('name', 'Weekly Game Day')
            ->set('type', 'game_day')
            ->set('start_date', $startDate)
            ->set('end_date', $endDate)
            ->set('venue_name', 'Test Arena')
            ->set('city', 'Austin')
            ->set('country', 'USA')
            ->set('max_participants', 20)
            ->set('individual_registration_fee', '25.00')
            ->set('early_bird_discount', '5.50')
            ->set('is_public', true)
            ->set('contact_email', 'org@example.com')
            ->call('create')
            ->assertRedirect();

        $event = Event::where('name->en', 'Weekly Game Day')->first();
        expect($event)->not->toBeNull();
        expect($event->organizer_id)->toBe($user->id);
        expect($event->status)->toBe(EventStatus::Draft);
        expect($event->type)->toBe(EventType::GameDay);
        expect($event->venue_name)->toBe('Test Arena');
        expect($event->max_participants)->toBe(20);
        // EUR inputs land in the database as integer cents
        expect($event->individual_registration_fee)->toBe(2500)
            ->and($event->early_bird_discount)->toBe(550);
    });

    it('rejects a non-numeric or negative registration fee', function ($badFee) {
        seedPermissions();
        $user = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $user->givePermissionTo('create event');

        actingAs($user);
        Livewire\Livewire::test(CreateEvent::class)
            ->set('name', 'Bad Fee Event')
            ->set('type', 'game_day')
            ->set('start_date', now()->addDays(14)->format('Y-m-d'))
            ->set('end_date', now()->addDays(16)->format('Y-m-d'))
            ->call('nextStep')
            ->set('step', 3)
            ->set('individual_registration_fee', $badFee)
            ->call('nextStep')
            ->assertHasErrors('individual_registration_fee');
    })->with([
        'not numeric' => ['twelve fifty'],
        'negative' => ['-5.00'],
    ]);

    it('stores rules as array from newline-separated text', function () {
        seedPermissions();
        $user = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $user->givePermissionTo('create event');

        actingAs($user);

        Livewire\Livewire::test(CreateEvent::class)
            ->set('step', 4)
            ->set('name', 'Rules Event')
            ->set('type', 'game_day')
            ->set('start_date', now()->addDays(14)->format('Y-m-d'))
            ->set('end_date', now()->addDays(16)->format('Y-m-d'))
            ->set('rules', "Rule one\nRule two\nRule three")
            ->call('create');

        $event = Event::where('name->en', 'Rules Event')->first();
        expect($event->rules)->toHaveCount(3);
        expect($event->rules[0])->toBe('Rule one');
    });

    it('stores registration window dates', function () {
        seedPermissions();
        $user = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $user->givePermissionTo('create event');

        actingAs($user);

        $opensAt = now()->addDays(2)->format('Y-m-d\TH:i');
        $closesAt = now()->addDays(10)->format('Y-m-d\TH:i');

        Livewire\Livewire::test(CreateEvent::class)
            ->set('step', 4)
            ->set('name', 'Window Event')
            ->set('type', 'game_day')
            ->set('start_date', now()->addDays(14)->format('Y-m-d'))
            ->set('end_date', now()->addDays(16)->format('Y-m-d'))
            ->set('registration_opens_at', $opensAt)
            ->set('registration_closes_at', $closesAt)
            ->call('create');

        $event = Event::where('name->en', 'Window Event')->first();
        expect($event->registration_opens_at)->not->toBeNull();
        expect($event->registration_closes_at)->not->toBeNull();
    });
});

// ── ManageEvent ────────────────────────────────────────

describe('ManageEvent', function () {
    it('denies non-organizer access', function () {
        $organizer = User::factory()->create();
        $otherUser = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);

        $event = Event::factory()->create(['organizer_id' => $organizer->id]);

        actingAs($otherUser);
        get(route('events.manage', ['slug' => $event->slug]))
            ->assertForbidden();
    });

    it('renders manage page for organizer', function () {
        $user = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $event = Event::factory()->create([
            'organizer_id' => $user->id,
            'name' => 'My Game Day',
        ]);

        actingAs($user);
        Livewire\Livewire::test(ManageEvent::class, ['slug' => $event->slug])
            ->assertOk()
            ->assertSee(__('common.action_save_changes', [], 'en'))
            ->assertSet('name', 'My Game Day');
    });

    it('populates form from existing event', function () {
        $user = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $event = Event::factory()->create([
            'organizer_id' => $user->id,
            'name' => 'Existing Event',
            'type' => 'convention',
            'venue_name' => 'Main Arena',
            'city' => 'Dallas',
            'individual_registration_fee' => 1250,
            'early_bird_discount' => 500,
        ]);

        actingAs($user);
        Livewire\Livewire::test(ManageEvent::class, ['slug' => $event->slug])
            ->assertSet('name', 'Existing Event')
            ->assertSet('type', 'convention')
            ->assertSet('venue_name', 'Main Arena')
            ->assertSet('city', 'Dallas')
            // Stored cents hydrate back into the EUR inputs
            ->assertSet('individual_registration_fee', '12.50')
            ->assertSet('early_bird_discount', '5.00');
    });

    it('saves changes to event', function () {
        $user = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $event = Event::factory()->create([
            'organizer_id' => $user->id,
            'name' => 'Old Name',
            'city' => 'Old City',
            'country' => 'US',
        ]);

        actingAs($user);
        $component = Livewire\Livewire::test(ManageEvent::class, ['slug' => $event->slug])
            ->set('name', 'New Name')
            ->set('city', 'New City')
            ->call('save');

        $component->assertHasNoErrors();
        expect(Event::find($event->id)->name)->toBe('New Name');
        expect(Event::find($event->id)->city)->toBe('New City');
    });

    it('saves capacity, fee, and early bird settings', function () {
        $user = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $event = Event::factory()->create([
            'organizer_id' => $user->id,
            'max_participants' => null,
            'individual_registration_fee' => 0,
        ]);

        actingAs($user);
        Livewire\Livewire::test(ManageEvent::class, ['slug' => $event->slug])
            ->set('max_participants', 25)
            ->set('individual_registration_fee', '15.00')
            ->set('early_bird_discount', '5.00')
            ->set('early_bird_deadline', now()->addDays(5)->format('Y-m-d\TH:i'))
            ->call('save')
            ->assertHasNoErrors();

        $fresh = $event->fresh();
        expect($fresh->max_participants)->toBe(25);
        expect($fresh->individual_registration_fee)->toBe(1500);
        expect($fresh->early_bird_discount)->toBe(500);
        expect($fresh->early_bird_deadline)->not->toBeNull();
    });

    it('rejects an invalid event type on save', function () {
        $user = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $event = Event::factory()->create(['organizer_id' => $user->id]);

        actingAs($user);
        Livewire\Livewire::test(ManageEvent::class, ['slug' => $event->slug])
            ->set('type', 'tournament')
            ->call('save')
            ->assertHasErrors('type');
    });

    it('publishes an event', function () {
        $user = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $event = Event::factory()->create([
            'organizer_id' => $user->id,
            'status' => 'draft',
        ]);

        actingAs($user);
        Livewire\Livewire::test(ManageEvent::class, ['slug' => $event->slug])
            ->call('publishEvent');

        expect($event->fresh()->status)->toBe(EventStatus::Published);
    });

    it('opens registration', function () {
        $user = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $event = Event::factory()->create([
            'organizer_id' => $user->id,
            'status' => 'published',
        ]);

        actingAs($user);
        Livewire\Livewire::test(ManageEvent::class, ['slug' => $event->slug])
            ->call('openRegistration');

        expect($event->fresh()->status)->toBe(EventStatus::RegistrationOpen);
    });

    it('closes registration', function () {
        $user = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $event = Event::factory()->create([
            'organizer_id' => $user->id,
            'status' => 'registration_open',
        ]);

        actingAs($user);
        Livewire\Livewire::test(ManageEvent::class, ['slug' => $event->slug])
            ->call('closeRegistration');

        expect($event->fresh()->status)->toBe(EventStatus::RegistrationClosed);
    });

    it('cancels an event', function () {
        $user = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $event = Event::factory()->create([
            'organizer_id' => $user->id,
            'status' => 'registration_open',
        ]);

        actingAs($user);
        Livewire\Livewire::test(ManageEvent::class, ['slug' => $event->slug])
            ->call('cancelEvent');

        expect($event->fresh()->status)->toBe(EventStatus::Cancelled);
    });
});

// ── EventAnnouncements ─────────────────────────────────

describe('EventAnnouncements', function () {
    it('renders announcements page for organizer', function () {
        $user = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $event = Event::factory()->create([
            'organizer_id' => $user->id,
            'name' => 'My Event',
        ]);

        actingAs($user);
        Livewire\Livewire::test(EventAnnouncements::class, ['slug' => $event->slug])
            ->assertOk()
            ->assertSee(__('events.content_no_announcements_yet', [], 'en'));
    });

    it('creates an announcement', function ($isPublished, $isPinned) {
        $user = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $event = Event::factory()->create(['organizer_id' => $user->id]);

        actingAs($user);
        Livewire\Livewire::test(EventAnnouncements::class, ['slug' => $event->slug])
            ->call('showCreateForm')
            ->set('title', 'Test Title')
            ->set('content', 'Test content.')
            ->set('is_published', $isPublished)
            ->set('is_pinned', $isPinned)
            ->call('save')
            ->assertSet('showForm', false);

        $announcement = EventAnnouncement::where('event_id', $event->id)->first();
        expect($announcement)->not->toBeNull();
        expect($announcement->title)->toBe('Test Title');
        expect($announcement->author_id)->toBe($user->id);
        expect($announcement->is_published)->toBe($isPublished);
        expect($announcement->is_pinned)->toBe($isPinned);
    })->with([
        'published, not pinned' => [true, false],
        'draft' => [false, false],
        'published, pinned' => [true, true],
    ]);

    it('validates required fields', function () {
        $user = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $event = Event::factory()->create(['organizer_id' => $user->id]);

        actingAs($user);
        Livewire\Livewire::test(EventAnnouncements::class, ['slug' => $event->slug])
            ->call('showCreateForm')
            ->set('title', '')
            ->set('content', '')
            ->call('save')
            ->assertHasErrors(['title', 'content']);
    });

    it('toggles announcement publish state', function ($initialPublished, $expectedAfterToggle) {
        $user = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $event = Event::factory()->create(['organizer_id' => $user->id]);
        $announcement = EventAnnouncement::create([
            'event_id' => $event->id,
            'author_id' => $user->id,
            'title' => 'Test',
            'content' => 'Content',
            'is_published' => $initialPublished,
        ]);

        actingAs($user);
        $component = Livewire\Livewire::test(EventAnnouncements::class, ['slug' => $event->slug]);

        if ($initialPublished) {
            $component->call('unpublishAnnouncement', $announcement->id);
        } else {
            $component->call('publishAnnouncement', $announcement->id);
        }

        expect($announcement->fresh()->is_published)->toBe($expectedAfterToggle);
    })->with([
        'publish draft' => [false, true],
        'unpublish published' => [true, false],
    ]);

    it('toggles pin on announcement', function () {
        $user = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $event = Event::factory()->create(['organizer_id' => $user->id]);
        $announcement = EventAnnouncement::create([
            'event_id' => $event->id,
            'author_id' => $user->id,
            'title' => 'Test',
            'content' => 'Content',
            'is_pinned' => false,
        ]);

        actingAs($user);
        Livewire\Livewire::test(EventAnnouncements::class, ['slug' => $event->slug])
            ->call('togglePin', $announcement->id);

        expect($announcement->fresh()->is_pinned)->toBeTrue();
    });

    it('deletes an announcement', function () {
        $user = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $event = Event::factory()->create(['organizer_id' => $user->id]);
        $announcement = EventAnnouncement::create([
            'event_id' => $event->id,
            'author_id' => $user->id,
            'title' => 'Delete Me',
            'content' => 'Content',
        ]);

        actingAs($user);
        Livewire\Livewire::test(EventAnnouncements::class, ['slug' => $event->slug])
            ->call('deleteAnnouncement', $announcement->id);

        expect(EventAnnouncement::find($announcement->id))->toBeNull();
    });

    it('edits an existing announcement', function () {
        $user = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $event = Event::factory()->create(['organizer_id' => $user->id]);
        $announcement = EventAnnouncement::create([
            'event_id' => $event->id,
            'author_id' => $user->id,
            'title' => 'Original Title',
            'content' => 'Original content',
            'is_published' => true,
        ]);

        actingAs($user);
        Livewire\Livewire::test(EventAnnouncements::class, ['slug' => $event->slug])
            ->call('editAnnouncement', $announcement->id)
            ->assertSet('editingId', $announcement->id)
            ->assertSet('title', 'Original Title')
            ->assertSet('content', 'Original content')
            ->assertSet('is_published', true)
            ->assertSet('showForm', true);
    });

    it('updates an existing announcement', function () {
        $user = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $event = Event::factory()->create(['organizer_id' => $user->id]);
        $announcement = EventAnnouncement::create([
            'event_id' => $event->id,
            'author_id' => $user->id,
            'title' => 'Old Title',
            'content' => 'Old content',
        ]);

        actingAs($user);
        Livewire\Livewire::test(EventAnnouncements::class, ['slug' => $event->slug])
            ->call('editAnnouncement', $announcement->id)
            ->set('title', 'Updated Title')
            ->set('content', 'Updated content')
            ->call('save');

        expect($announcement->fresh()->title)->toBe('Updated Title');
        expect($announcement->fresh()->content)->toBe('Updated content');
    });

    it('filters by published status', function () {
        $user = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $event = Event::factory()->create(['organizer_id' => $user->id]);

        EventAnnouncement::create([
            'event_id' => $event->id, 'author_id' => $user->id,
            'title' => 'Published One', 'content' => 'c1', 'is_published' => true,
        ]);
        EventAnnouncement::create([
            'event_id' => $event->id, 'author_id' => $user->id,
            'title' => 'Draft One', 'content' => 'c2', 'is_published' => false,
        ]);

        actingAs($user);
        $component = Livewire\Livewire::test(EventAnnouncements::class, ['slug' => $event->slug])
            ->call('setFilterStatus', 'published');

        $announcements = $component->instance()->announcements;
        expect($announcements->count())->toBe(1);
        expect($announcements->first()->title)->toBe('Published One');
    });

    it('shows counts correctly', function () {
        $user = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $event = Event::factory()->create(['organizer_id' => $user->id]);

        EventAnnouncement::create([
            'event_id' => $event->id, 'author_id' => $user->id,
            'title' => 'Pub1', 'content' => 'c1', 'is_published' => true,
        ]);
        EventAnnouncement::create([
            'event_id' => $event->id, 'author_id' => $user->id,
            'title' => 'Pub2', 'content' => 'c2', 'is_published' => true, 'is_pinned' => true,
        ]);
        EventAnnouncement::create([
            'event_id' => $event->id, 'author_id' => $user->id,
            'title' => 'Draft', 'content' => 'c3', 'is_published' => false,
        ]);

        actingAs($user);
        $component = Livewire\Livewire::test(EventAnnouncements::class, ['slug' => $event->slug]);

        $counts = $component->instance()->counts;
        expect($counts['total'])->toBe(3);
        expect($counts['published'])->toBe(2);
        expect($counts['draft'])->toBe(1);
        expect($counts['pinned'])->toBe(1);
    });

    it('cancels form and resets state', function () {
        $user = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $event = Event::factory()->create(['organizer_id' => $user->id]);

        actingAs($user);
        Livewire\Livewire::test(EventAnnouncements::class, ['slug' => $event->slug])
            ->call('showCreateForm')
            ->set('title', 'Some title')
            ->call('cancelForm')
            ->assertSet('showForm', false)
            ->assertSet('title', '')
            ->assertSet('editingId', null);
    });

    it('sorts pinned announcements first', function () {
        $user = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
        $event = Event::factory()->create(['organizer_id' => $user->id]);

        EventAnnouncement::create([
            'event_id' => $event->id, 'author_id' => $user->id,
            'title' => 'Regular', 'content' => 'c1', 'is_published' => true,
        ]);
        EventAnnouncement::create([
            'event_id' => $event->id, 'author_id' => $user->id,
            'title' => 'Pinned', 'content' => 'c2', 'is_published' => true, 'is_pinned' => true,
        ]);

        actingAs($user);
        $component = Livewire\Livewire::test(EventAnnouncements::class, ['slug' => $event->slug]);
        $announcements = $component->instance()->announcements;

        expect($announcements->first()->title)->toBe('Pinned');
    });
});

// ── CreateEvent — place chosen in the picker (M086/S06-T03) ───
//
// The venue step embeds the events VenuePicker: a stored venue, or a place
// that does not exist yet. The place is created only when the event is saved,
// through VenueIntakeService, and the free-text venue columns follow it; with
// no place the typed text is saved as before and location_id stays null.
// One Http::fake callback per test: callbacks stack (KNOWLEDGE L417).

/**
 * The café candidate as the intake stores it: node 240109034, Torstraße 2, Berlin.
 *
 * @return array<string, mixed>
 */
function createEventCafeCandidate(): array
{
    return [
        'osm_type' => 'node',
        'osm_id' => 240109034,
        'osm_class' => 'amenity',
        'wikidata_id' => 'Q7654321',
        'name' => 'Spielcafé Mitte',
        'display_name' => 'Spielcafé Mitte, Torstraße 2, Mitte, Berlin, Deutschland',
        'latitude' => 52.5288,
        'longitude' => 13.3994,
        'address' => [
            'road' => 'Torstraße',
            'house_number' => '2',
            'postcode' => '10119',
            'city' => 'Berlin',
            'country_code' => 'DEU',
        ],
        'addresstype' => 'amenity',
        'country_code' => 'DEU',
        'place_id' => '258812411',
    ];
}

/**
 * The Nominatim /reverse body for Berlin, relation 62422 — the hub a Berlin
 * place is linked to on creation.
 *
 * @return array<string, mixed>
 */
function createEventBerlinReverse(): array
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
 * Answer the hub link's /reverse lookup of a created Berlin place, and refuse
 * any other request. Call serializeCityRegistryWrites() alongside: the link
 * creates one registry row with a fixed slug and OSM id.
 */
function createEventFakeHubLookup(): void
{
    // No return type: Http::response() answers with a promise.
    Http::fake(function (HttpRequest $request) {
        if (str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/reverse')) {
            return Http::response(createEventBerlinReverse(), 200);
        }

        throw new RuntimeException('Unexpected request while saving: '.$request->method().' '.$request->uri());
    });
}

/**
 * Fail the test on any request at all.
 */
function createEventFakeNothing(): void
{
    Http::fake(function (HttpRequest $request) {
        throw new RuntimeException('The save must stay offline (still requested: '.$request->method().' '.$request->uri().')');
    });
}

/**
 * A valid event form on its last step for an organizer; the place is added
 * by the test, as the picker hands it over.
 */
function createEventForm(User $organizer, string $name = 'Placed Event'): Testable
{
    return Livewire\Livewire::actingAs($organizer)
        ->test(CreateEvent::class)
        ->set('name', $name)
        ->set('start_date', now()->addDays(14)->format('Y-m-d'))
        ->set('end_date', now()->addDays(16)->format('Y-m-d'))
        ->set('step', 4);
}

/**
 * Whether the rendered venue step shows the input or textarea with the given
 * id as read-only, read off the tag itself.
 */
function createEventFieldIsReadOnly(string $html, string $id): bool
{
    return (bool) preg_match('/<(?:input|textarea)\b[^>]*\bid="'.preg_quote($id, '/').'"[^>]*\breadonly/', $html);
}

describe('CreateEvent — place chosen in the picker', function () {
    it('carries the picker choice, filling the venue text from a stored venue, and clears it on removal', function () {
        $organizer = eventTestOrganizer();
        $venue = Location::factory()->create([
            'name' => 'Board Cafe',
            'address' => 'Torstraße 1',
            'city' => 'Berlin',
            'postal_code' => '10119',
            'country' => 'DEU',
        ]);

        Livewire\Livewire::actingAs($organizer)->test(CreateEvent::class)
            ->set('step', 2)
            ->set('venue_name', 'Typed Hall')
            ->set('city', 'Austin')
            // A stored venue: its row id, no key, and the inputs show its details.
            ->dispatch('place-selected', candidateKey: null, label: 'Board Cafe', isVenue: true, locationId: $venue->id, address: null)
            ->assertSet('location_id', $venue->id)
            ->assertSet('pending_place_key', null)
            ->assertSet('venue_name', 'Board Cafe')
            ->assertSet('venue_address', 'Torstraße 1')
            ->assertSet('city', 'Berlin')
            ->assertSet('postal_code', '10119')
            ->assertSet('country', 'DEU')
            // A place that does not exist yet: the key and the typed fallbacks.
            ->dispatch('place-selected', candidateKey: 'venue-candidate:'.str_repeat('a', 32), label: 'My Spot', isVenue: false, locationId: null, address: '12 Side St, Berlin')
            ->assertSet('location_id', null)
            ->assertSet('pending_place_key', 'venue-candidate:'.str_repeat('a', 32))
            ->assertSet('pending_place_name', 'My Spot')
            ->assertSet('pending_place_address', '12 Side St, Berlin')
            ->assertSet('venue_name', 'My Spot')
            ->assertSet('venue_address', '12 Side St, Berlin')
            ->assertSet('city', '')
            ->dispatch('location-removed')
            ->assertSet('location_id', null)
            ->assertSet('pending_place_key', null)
            ->assertSet('pending_place_name', null);
    });

    it('shows the venue inputs editable by default and read-only once a place is chosen', function () {
        $organizer = eventTestOrganizer();

        $component = Livewire\Livewire::actingAs($organizer)->test(CreateEvent::class)->set('step', 2);

        $html = $component->html();

        expect(createEventFieldIsReadOnly($html, 'event-venue-name'))->toBeFalse()
            ->and(createEventFieldIsReadOnly($html, 'event-address'))->toBeFalse();
        $component
            ->assertSeeHtml('<details open class="group">')
            ->assertSee(__('events.action_enter_details_manually'))
            ->assertDontSee(__('events.content_venue_follows_place'));

        $venue = Location::factory()->create(['name' => 'Board Cafe', 'city' => 'Berlin']);

        $html = $component
            ->dispatch('place-selected', candidateKey: null, label: 'Board Cafe', isVenue: true, locationId: $venue->id, address: null)
            ->assertSee(__('events.content_venue_follows_place'))
            ->assertSeeHtml('<details class="group">')
            ->assertDontSeeHtml('<details open class="group">')
            ->html();

        foreach (['event-venue-name', 'event-address', 'event-city', 'event-country', 'event-postal-code'] as $id) {
            expect(createEventFieldIsReadOnly($html, $id))->toBeTrue();
        }
    });

    it('stores a chosen stored venue and derives the venue text from it', function () {
        createEventFakeNothing();
        $organizer = eventTestOrganizer();
        $venue = Location::factory()->create([
            'name' => 'Board Cafe',
            'address' => 'Torstraße 1',
            'city' => 'Berlin',
            'postal_code' => '10119',
            'country' => 'DEU',
        ]);

        createEventForm($organizer)
            // Text typed before the place was chosen must not win over the place.
            ->set('venue_name', 'Typed Hall')
            ->set('city', 'Austin')
            ->dispatch('place-selected', candidateKey: null, label: 'Board Cafe', isVenue: true, locationId: $venue->id, address: null)
            ->call('create')
            ->assertRedirect()
            ->assertHasNoErrors();

        $event = Event::where('name->en', 'Placed Event')->firstOrFail();

        expect($event->location_id)->toBe($venue->id)
            ->and($event->venue_name)->toBe('Board Cafe')
            ->and($event->venue_address)->toBe('Torstraße 1')
            ->and($event->city)->toBe('Berlin')
            ->and($event->postal_code)->toBe('10119')
            ->and($event->country)->toBe('DEU');
        Http::assertNothingSent();
    });

    it('creates a new place exactly once at save and points the event at it', function () {
        serializeCityRegistryWrites();
        createEventFakeHubLookup();
        $organizer = eventTestOrganizer();
        $key = app(VenueIntakeService::class)->storeCandidates([createEventCafeCandidate()], $organizer->getKey());
        $locations = Location::withoutGlobalScope('unmerged')->count();

        // The key alone is not a place: nothing exists before the save.
        expect(Location::withoutGlobalScope('unmerged')->where('osm_id', 240109034)->exists())->toBeFalse();

        createEventForm($organizer, 'Cafe Event')
            ->set('pending_place_key', $key)
            ->set('pending_place_name', 'Spielcafé Mitte')
            ->call('create')
            ->assertRedirect()
            ->assertHasNoErrors();

        $place = Location::withoutGlobalScope('unmerged')->where('osm_id', 240109034)->firstOrFail();
        $event = Event::where('name->en', 'Cafe Event')->firstOrFail();

        expect(Location::withoutGlobalScope('unmerged')->count())->toBe($locations + 1)
            ->and($place->source)->toBe('venue')
            ->and($place->venueStatus())->toBe(Location::VENUE_STATUS_SUGGESTED)
            ->and($event->location_id)->toBe($place->getKey())
            ->and($event->venue_name)->toBe('Spielcafé Mitte')
            ->and($event->venue_address)->toBe('Torstraße 2')
            ->and($event->city)->toBe('Berlin')
            ->and($event->postal_code)->toBe('10119')
            ->and($event->country)->toBe('DEU');

        // The same key saved again resolves to the same row: created once.
        createEventForm($organizer, 'Second Cafe Event')
            ->set('pending_place_key', $key)
            ->set('pending_place_name', 'Spielcafé Mitte')
            ->call('create')
            ->assertRedirect()
            ->assertHasNoErrors();

        expect(Location::withoutGlobalScope('unmerged')->where('osm_id', 240109034)->count())->toBe(1)
            ->and(Location::withoutGlobalScope('unmerged')->count())->toBe($locations + 1)
            ->and(Event::where('location_id', $place->getKey())->count())->toBe(2)
            // Only the first save asked the hub.
            ->and(Http::recorded())->toHaveCount(1);
    });

    it('saves free text alone with no place', function () {
        createEventFakeNothing();
        $organizer = eventTestOrganizer();

        createEventForm($organizer, 'Free Text Event')
            ->set('venue_name', 'Typed Hall')
            ->set('venue_address', '12 Side St')
            ->set('city', 'Austin')
            ->set('postal_code', '78701')
            ->set('country', 'USA')
            ->call('create')
            ->assertRedirect()
            ->assertHasNoErrors();

        $event = Event::where('name->en', 'Free Text Event')->firstOrFail();

        expect($event->location_id)->toBeNull()
            ->and($event->venue_name)->toBe('Typed Hall')
            ->and($event->venue_address)->toBe('12 Side St')
            ->and($event->city)->toBe('Austin')
            ->and($event->postal_code)->toBe('78701')
            ->and($event->country)->toBe('USA');
        Http::assertNothingSent();
    });

    it('fails the save with the choose-again message when the key expired, back on the venue step, and creates nothing', function () {
        createEventFakeNothing();
        $organizer = eventTestOrganizer();
        $key = app(VenueIntakeService::class)->storeCandidates([createEventCafeCandidate()], $organizer->getKey());
        $events = Event::count();
        $locations = Location::withoutGlobalScope('unmerged')->count();

        // Candidate lists live thirty minutes.
        $this->travel(31)->minutes();

        createEventForm($organizer, 'Expired Place Event')
            ->set('pending_place_key', $key)
            ->set('pending_place_name', 'Spielcafé Mitte')
            ->call('create')
            ->assertHasErrors(['location_id'])
            ->assertNoRedirect()
            // The form is stepped: the message is only a message where the
            // picker sits, so the organizer is sent back to that step.
            ->assertSet('step', 2)
            ->assertSee(__('location.error_place_no_longer_available'))
            ->assertSeeHtml('role="alert"')
            // The picker is a child of the form: Livewire renders a child as a
            // stub in a later parent response, so its reset is asserted as the
            // event addressed to it.
            ->assertDispatchedTo(VenuePicker::class, 'place-selection-expired')
            ->assertSet('pending_place_key', null)
            ->assertSet('pending_place_name', null)
            ->assertSet('location_id', null);

        expect(Event::count())->toBe($events)
            ->and(Location::withoutGlobalScope('unmerged')->count())->toBe($locations);
        Http::assertNothingSent();
    });
});
