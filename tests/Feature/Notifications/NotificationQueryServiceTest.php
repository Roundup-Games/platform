<?php

use App\Models\Event;
use App\Models\EventAnnouncement;
use App\Models\Game;
use App\Models\User;
use App\Notifications\EntityCancelled;
use App\Notifications\EntityInvitation;
use App\Notifications\EventAnnouncementPublished;
use App\Notifications\EventCancelled;
use App\Notifications\EventCoOrganizerAdded;
use App\Notifications\NewFollower;
use App\Notifications\ParticipantJoined;
use App\Services\NotificationQueryService;
use Composer\Autoload\ClassLoader;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->service = new NotificationQueryService;
    $this->user = User::factory()->create();
});

// ── getGroupedForUser ─────────────────────────────────────────

describe('getGroupedForUser', function () {
    it('groups single notification correctly including group_key structure', function () {
        $follower = User::factory()->create(['name' => 'Alice']);
        $this->user->notify(new NewFollower($follower));

        $groups = $this->service->getGroupedForUser($this->user);

        expect($groups)->toHaveCount(1);

        $group = $groups->first();
        expect($group->type)->toBe('NewFollower');
        expect($group->count)->toBe(1);
        expect($group->actorNames)->toBe(['Alice']);
        expect($group->displayString)->toBe('Alice followed you');
        expect($group->isRead)->toBeFalse();
        // group_key includes type and date
        expect($group->groupKey)->toStartWith('NewFollower_');
        expect($group->groupKey)->toContain(now()->toDateString());
    });

    it('groups multiple same-type notifications on the same day', function () {
        $follower1 = User::factory()->create(['name' => 'Alice']);
        $follower2 = User::factory()->create(['name' => 'Bob']);
        $follower3 = User::factory()->create(['name' => 'Carol']);

        $this->user->notify(new NewFollower($follower1));
        $this->user->notify(new NewFollower($follower2));
        $this->user->notify(new NewFollower($follower3));

        $groups = $this->service->getGroupedForUser($this->user);

        expect($groups)->toHaveCount(1);

        $group = $groups->first();
        expect($group->type)->toBe('NewFollower');
        expect($group->count)->toBe(3);
        expect($group->actorNames)->toHaveCount(3);
        expect($group->displayString)->toBe('Alice, Bob, and 1 other followed you');
        expect($group->isRead)->toBeFalse();
    });

    it('creates separate groups for different notification types', function () {
        $follower = User::factory()->create(['name' => 'Alice']);
        $inviter = User::factory()->create();
        $game = Game::factory()->create();

        $this->user->notify(new NewFollower($follower));
        $this->user->notify(new EntityInvitation($game, $inviter));

        $groups = $this->service->getGroupedForUser($this->user);

        expect($groups)->toHaveCount(2);

        $types = $groups->pluck('type')->toArray();
        expect($types)->toContain('NewFollower');
        expect($types)->toContain('EntityInvitation');
    });

    it('marks group as read when all notifications are read', function () {
        $follower = User::factory()->create(['name' => 'Alice']);
        $this->user->notify(new NewFollower($follower));

        $this->user->notifications()->first()->markAsRead();

        $groups = $this->service->getGroupedForUser($this->user);
        expect($groups->first()->isRead)->toBeTrue();
    });

    it('marks group as unread when any notification is unread', function () {
        $follower = User::factory()->create(['name' => 'Alice']);
        $this->user->notify(new NewFollower($follower));
        $this->user->notify(new NewFollower($follower));

        // Mark only first as read
        $this->user->notifications()->first()->markAsRead();

        $groups = $this->service->getGroupedForUser($this->user);
        expect($groups->first()->isRead)->toBeFalse();
    });

    it('produces two-actor display string correctly', function () {
        $follower1 = User::factory()->create(['name' => 'Alice']);
        $follower2 = User::factory()->create(['name' => 'Bob']);

        $this->user->notify(new NewFollower($follower1));
        $this->user->notify(new NewFollower($follower2));

        $groups = $this->service->getGroupedForUser($this->user);
        expect($groups->first()->displayString)->toBe('Alice and Bob followed you');
    });

    it('deduplicates actor names', function () {
        $follower = User::factory()->create(['name' => 'Alice']);

        // Same follower sends multiple follow notifications
        $this->user->notify(new NewFollower($follower));
        $this->user->notify(new NewFollower($follower));

        $groups = $this->service->getGroupedForUser($this->user);
        $group = $groups->first();

        expect($group->count)->toBe(2);
        expect($group->actorNames)->toBe(['Alice']);
        expect($group->displayString)->toBe('Alice followed you');
    });

    it('resolves category from notification type', function () {
        $follower = User::factory()->create();
        $this->user->notify(new NewFollower($follower));

        $groups = $this->service->getGroupedForUser($this->user);
        expect($groups->first()->category)->toBe('new_follower');
    });
});

// ── getPaginatedForUser ───────────────────────────────────────

describe('getPaginatedForUser', function () {
    it('returns paginator with grouped items', function () {
        $follower = User::factory()->create(['name' => 'Alice']);
        $this->user->notify(new NewFollower($follower));

        $paginator = $this->service->getPaginatedForUser($this->user);

        expect($paginator)->toBeInstanceOf(LengthAwarePaginator::class);
        expect($paginator->items())->toHaveCount(1);
        expect($paginator->total())->toBe(1);
    });

    it('paginates correctly with multiple pages', function () {
        for ($i = 0; $i < 25; $i++) {
            $follower = User::factory()->create(['name' => "User{$i}"]);
            $this->user->notify(new NewFollower($follower));
        }

        $paginator = $this->service->getPaginatedForUser($this->user, 10);

        expect($paginator->total())->toBe(25);
        expect($paginator->perPage())->toBe(10);
    });

    it('preserves group structure in paginated results', function () {
        $follower1 = User::factory()->create(['name' => 'Alice']);
        $follower2 = User::factory()->create(['name' => 'Bob']);

        $this->user->notify(new NewFollower($follower1));
        $this->user->notify(new NewFollower($follower2));

        $paginator = $this->service->getPaginatedForUser($this->user);

        $items = $paginator->items();
        expect($items)->toHaveCount(1);

        $group = $items[0];
        expect($group->count)->toBe(2);
        expect($group->displayString)->toBe('Alice and Bob followed you');
    });
});

// ── display string patterns ───────────────────────────────────

describe('display strings', function () {
    it('handles notification types without actors (status changes)', function () {
        $game = Game::factory()->create(['name' => ['en' => 'Epic Quest']]);
        $this->user->notify(new EntityCancelled($game));

        $groups = $this->service->getGroupedForUser($this->user);
        $group = $groups->first();

        expect($group->actorNames)->toBeEmpty();
        expect($group->displayString)->toBe('Game cancelled: Epic Quest');
    });

    it('labels each event notification type with its own verb instead of the shared registration-category verb', function () {
        $organizer = User::factory()->create();
        $event = Event::factory()->create(['organizer_id' => $organizer->id]);
        $announcement = EventAnnouncement::create([
            'event_id' => $event->id,
            'author_id' => $organizer->id,
            'title' => ['en' => 'Schedule update'],
            'content' => ['en' => 'Doors open at 10:00.'],
            'is_published' => true,
            'visibility' => 'registered',
        ]);

        // All three share data.type 'event_registration' for category grouping;
        // their bell-row display must still resolve a type-specific verb.
        $this->user->notify(new EventCoOrganizerAdded($event, $organizer));
        $this->user->notify(new EventCancelled($event));
        $this->user->notify(new EventAnnouncementPublished($announcement, $event));

        $byType = $this->service->getGroupedForUser($this->user)->keyBy('type');

        expect($byType['EventCoOrganizerAdded']->displayString)->toBe('Added as co-organizer: '.$event->name);
        expect($byType['EventCancelled']->displayString)->toBe('Event cancelled: '.$event->name);
        expect($byType['EventAnnouncementPublished']->displayString)->toBe('New announcement: '.$event->name);

        foreach ($byType as $display) {
            expect($display->displayString)->not->toContain('Registration confirmed');
        }
    });

    it('handles invitation display strings with entity context', function () {
        $inviter = User::factory()->create(['name' => 'Dana']);
        $game = Game::factory()->create(['name' => ['en' => 'Test Game']]);

        $this->user->notify(new EntityInvitation($game, $inviter));

        $groups = $this->service->getGroupedForUser($this->user);
        $group = $groups->first();

        // displayString keeps the actor-verb pattern every actor row uses
        // (the plain-text a11y twin never embeds the entity for actor rows).
        expect($group->displayString)->toBe('Dana invited you to a game');

        // The RENDERED row carries the linked entity: the unified-class name
        // key (game_name/campaign_name) resolves through the entity type, so
        // the bell row names and links the game (regression pin — deriving
        // the key from the wire type lost the entity entirely, leaving the
        // row with no navigation target at all).
        expect($group->displayHtml)->toContain('>Test Game</a>');
        expect($group->displayHtml)->toContain($group->actionUrl);
    });

    it('handles participant joined with entity context', function () {
        $participant = User::factory()->create(['name' => 'Eve']);
        $game = Game::factory()->create(['name' => ['en' => 'My Game']]);

        $this->user->notify(new ParticipantJoined($participant, $game, 'game'));

        $groups = $this->service->getGroupedForUser($this->user);
        $group = $groups->first();

        expect($group->displayString)->toBe('Eve joined');
    });
});

// ── retired notification classes ──────────────────────────────

describe('rows of a retired notification class', function () {
    it('skips a stored row whose notification class no longer exists', function () {
        // notifications.type holds the class name. When a notice is retired its
        // class disappears while rows already delivered to users remain: such a
        // row has no verb, actor or category left to render, so neither read
        // path may surface it (the class-less fallback prints a humanized
        // namespace) — and it must not hide the live rows around it.
        $retiredClass = 'App\\Notifications\\RetiredNoticeRow';
        expect(class_exists($retiredClass))->toBeFalse();

        $follower = User::factory()->create(['name' => 'Alice']);
        $this->user->notify(new NewFollower($follower));
        $this->user->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => $retiredClass,
            'data' => [
                'type' => 'retired_notice_row',
                'entity_name' => 'Ghost Game',
                'entity_id' => (string) Str::uuid(),
                'action_url' => '/en/games/ghost',
            ],
        ]);
        $this->user->notify(new NewFollower($follower));

        $groups = $this->service->getGroupedForUser($this->user);
        expect($groups)->toHaveCount(1)
            ->and($groups->first()->type)->toBe('NewFollower')
            ->and($groups->first()->count)->toBe(2);

        $items = $this->service->getPaginatedForUser($this->user)->items();
        expect($items)->toHaveCount(1)
            ->and($items[0]->type)->toBe('NewFollower');
    });

    it('skips a stored row of a PSR-4-mappable retired class without surfacing the autoloader include failure', function () {
        // The web runtime converts the E_WARNING emitted by the failed
        // Composer include of a missing App\Notifications\* class into an
        // ErrorException (that combination 500s every page this service
        // feeds). This happens whenever the autoload map is stale — built
        // while the class still existed — because a classmap hit attempts
        // the include unconditionally. A fresh map never gets that far: the
        // PSR-4 fallback checks the file first, so class_exists() returns
        // false without a warning, guard or no guard. Seed exactly that
        // stale entry here — on a fresh map (CI, a new vendor/) the probe
        // never fires and this case would pass with or without the guard.
        // No custom error handler is needed: Laravel's own HandleExceptions
        // handler is the active one inside a feature test, in the test body
        // and inside a request alike.
        $retiredClass = 'App\\Notifications\\SeatDemoted';
        $missingFile = app_path('Notifications/SeatDemoted.php');
        expect(is_file($missingFile))->toBeFalse();

        $loaders = ClassLoader::getRegisteredLoaders();
        $loader = $loaders[realpath(base_path('vendor'))] ?? reset($loaders);
        $loader->addClassMap([$retiredClass => $missingFile]);
        expect($loader->findFile($retiredClass))->toBe($missingFile);

        try {
            // Positive control: the seeded map reproduces the failure. If this
            // stops throwing, Composer no longer attempts the include on a
            // classmap hit and the guard (and this case) can be retired.
            expect(fn () => class_exists($retiredClass))->toThrow(ErrorException::class);

            $reader = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);
            $follower = User::factory()->create(['name' => 'Alice']);
            $reader->notify(new NewFollower($follower));
            $reader->notifications()->create([
                'id' => (string) Str::uuid(),
                'type' => $retiredClass,
                'data' => [
                    'type' => 'seat_demoted',
                    'entity_name' => 'Ghost Game',
                    'entity_id' => (string) Str::uuid(),
                    'action_url' => '/en/games/ghost',
                ],
            ]);

            // B9 at HTTP level, under the application's own error handler: the
            // navbar bell renders on every authenticated page, the page on its
            // own route. Both 500'd while the stored row existed (M085/S01 UAT).
            $this->withoutExceptionHandling();
            $this->actingAs($reader)->get('/en/notifications')
                ->assertOk()
                ->assertSee('Alice', false)
                ->assertDontSee('Ghost Game', false);
            $this->get('/en/dashboard')->assertOk();

            // The read-side helpers and both read paths, same stale map.
            expect(NotificationQueryService::classExistsQuietly($retiredClass))->toBeFalse()
                ->and(NotificationQueryService::shortNameFor($retiredClass))->toBeNull();

            $groups = $this->service->getGroupedForUser($reader);
            expect($groups)->toHaveCount(1)
                ->and($groups->first()->type)->toBe('NewFollower');

            $items = $this->service->getPaginatedForUser($reader)->items();
            expect($items)->toHaveCount(1)
                ->and($items[0]->type)->toBe('NewFollower');
        } finally {
            // Drop the seeded entry so no later test in this worker sees the stale map.
            $classMap = new ReflectionProperty($loader, 'classMap');
            $entries = $classMap->getValue($loader);
            unset($entries[$retiredClass]);
            $classMap->setValue($loader, $entries);
        }
    });
});
