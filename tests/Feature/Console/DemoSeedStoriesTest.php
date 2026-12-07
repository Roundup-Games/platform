<?php

use App\Console\Dev\DemoSeedCommand;
use App\Dto\CharterContent;
use App\Livewire\Billing\BillingPortal;
use App\Livewire\Billing\MembershipPage;
use App\Livewire\Notifications\NotificationsPage;
use App\Models\Campaign;
use App\Models\Game;
use App\Models\User;
use App\Notifications\ApplicationApproved;
use App\Notifications\DebriefingAvailable;
use App\Notifications\EntityCancelled;
use App\Notifications\EntityInvitation;
use App\Notifications\EventAnnouncementPublished;
use App\Notifications\EventRegistrationConfirmed;
use App\Notifications\NewApplication;
use App\Notifications\NewFollower;
use App\Notifications\ParticipantJoined;
use App\Notifications\PromotedFromBench;
use App\Notifications\RecapPosted;
use App\Notifications\ReviewReported;
use App\Notifications\SessionReminder;
use App\Notifications\WaitlistPromoted;
use App\Services\GmRoleService;
use App\Services\NotificationQueryService;
use Database\Seeders\MembershipTypeSeeder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Livewire\Livewire;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\ExpectationFailedException;

/*
|--------------------------------------------------------------------------
| DemoSeedCommand — the demo's stories
|--------------------------------------------------------------------------
|
| What a visitor only sees in the full seed (not with --cohort-only):
| notifications, events, campaign charters and journals, bulletins, teams
| and memberships. DemoSeedCommandTest runs the full seed once to prove the
| insert paths; these pin what the inserted content is worth.
|
| One story per theme, each against a fresh full seed at toy scale and torn
| down afterwards, as DemoCohortProofTest consolidated its proofs: a seed at
| this scale takes about five seconds, and this file holds the city registry
| lock while it runs, so a test that pays for a seed of its own holds every
| other test that writes a hub for that long. Each part keeps the name its
| test had, and a failure says that name (demoStoryPart). The badge sweep has
| a file of its own, DemoSeedBadgesTest, in the nightly group.
*/

beforeEach(function () {
    // The seed writes three hubs with fixed slugs and OSM ids, and their
    // cells: fixed registry keys, so this file takes the city lock
    // (serializeCityRegistryWrites, tests/Pest.php).
    serializeCityRegistryWrites();

    seedDemoGameSystems();

    // The membership plans the game masters' memberships are built from.
    $this->seed(MembershipTypeSeeder::class);

    // Enough organizers for every kind of story to exist: completed
    // campaigns among them, and more than one long enough for a badge.
    $this->artisan('demo:seed', [
        '--users' => '200',
        '--gms' => '60',
        '--subscribers' => '6',
    ])->assertSuccessful();
});

afterEach(function () {
    $this->artisan('demo:teardown', ['--force' => true])->assertSuccessful();
});

/**
 * One part of a story, under the name its test had while every part was a
 * test of its own: an assertion that fails says that name first, so the
 * failure still reads as which story broke.
 *
 * @param  Closure(): void  $part
 */
function demoStoryPart(string $name, Closure $part): void
{
    try {
        $part();
    } catch (ExpectationFailedException $failure) {
        throw new ExpectationFailedException($name."\n\n".$failure->getMessage(), $failure->getComparisonFailure(), $failure);
    } catch (AssertionFailedError $failure) {
        throw new AssertionFailedError($name."\n\n".$failure->getMessage(), 0, $failure);
    }
}

/** @return Collection<int, User> */
function demoStoryUsers()
{
    return User::where('email', 'like', '%@example.org')->get();
}

/**
 * The notifications stored for the demo members, with their data decoded.
 *
 * @return list<array{type: string, data: array<string, mixed>}>
 */
function demoStoryNotifications()
{
    $users = demoStoryUsers();

    return DB::table('notifications')
        ->where('notifiable_type', (new User)->getMorphClass())
        ->whereIn('notifiable_id', $users->pluck('id'))
        ->get()
        ->map(fn (object $notification): array => [
            'type' => (string) $notification->type,
            'data' => json_decode((string) $notification->data, true) ?? [],
        ])
        ->all();
}

it('tells the notification stories, each tied to what it names, and leaves none behind at teardown', function () {
    demoStoryPart('stores notifications the notification page can render, each built by the class it names', function () {
        $notifications = demoStoryNotifications();

        expect($notifications)->not->toBeEmpty();

        $classes = [];
        foreach ($notifications as $notification) {
            $classes[] = $notification['type'];

            // The page renders a row from the class it names and the data that class wrote.
            expect(class_exists($notification['type']))->toBeTrue()
                ->and(NotificationQueryService::shortNameFor($notification['type']))->not->toBeNull()
                ->and($notification['data']['type'] ?? null)->toBeString();
        }

        // A demo member's bell holds the stories the platform tells: being
        // invited, approved, reminded, moved off a waitlist or a bench; for
        // hosts: applications, joins, reviews, followers.
        foreach ([
            EntityInvitation::class, ApplicationApproved::class, SessionReminder::class, NewApplication::class,
            ParticipantJoined::class, ReviewReported::class, RecapPosted::class, NewFollower::class,
            WaitlistPromoted::class, PromotedFromBench::class, EntityCancelled::class, DebriefingAvailable::class,
        ] as $class) {
            expect($classes)->toContain($class);
        }

        // No stored notification points at a class that is gone or sits outside the demo.
        $orphans = DB::table('notifications')
            ->where('notifiable_type', '!=', (new User)->getMorphClass())
            ->orWhereNotIn('notifiable_id', demoStoryUsers()->pluck('id'))
            ->count();

        expect($orphans)->toBe(0);
    });

    demoStoryPart('renders a member\'s notifications on the notifications page', function () {
        $reader = null;
        $entityName = null;

        // The page shows the ten newest groups, so the notification to look for
        // is a reader's newest one that names an entity: anything older need not
        // be on the page.
        foreach (demoStoryUsers() as $user) {
            $newest = $user->notifications()->orderByDesc('created_at')->orderByDesc('id')->first();
            $data = $newest?->data;

            if (is_array($data) && is_string($data['entity_name'] ?? null) && $data['entity_name'] !== '') {
                $reader = $user;
                $entityName = $data['entity_name'];

                break;
            }
        }

        expect($reader)->not->toBeNull()
            ->and($entityName)->not->toBeNull();

        // Compared the way the page renders it: a name with an ampersand is escaped.
        Livewire::actingAs($reader)
            ->test(NotificationsPage::class)
            ->assertOk()
            ->assertSee($entityName);
    });

    demoStoryPart('ties every notification to a demo game, campaign, review or member it names', function () {
        $users = demoStoryUsers();
        $gameIds = Game::whereIn('owner_id', $users->pluck('id'))->pluck('id');
        $campaignIds = Campaign::whereIn('owner_id', $users->pluck('id'))->pluck('id');
        // Reviews are written about games and about campaigns.
        $reviewIds = DB::table('reviews')->where(fn ($query) => $query->whereIn('reviewable_id', $gameIds)->orWhereIn('reviewable_id', $campaignIds))->pluck('id');
        $memberIds = $users->pluck('id');

        $checked = 0;
        foreach (demoStoryNotifications() as $notification) {
            $data = $notification['data'];

            // Several kinds name their subject "entity_id" with an entity type.
            if (isset($data['entity_id'], $data['entity_type'])) {
                $data[$data['entity_type'].'_id'] = $data['entity_id'];
            }

            if (isset($data['game_id'], $data['campaign_id'])) {
                expect($gameIds)->toContain($data['game_id'])
                    ->and($campaignIds)->toContain($data['campaign_id']);
                $checked++;
            } elseif (isset($data['game_id'])) {
                expect($gameIds)->toContain($data['game_id']);
                $checked++;
            }

            if (isset($data['review_id'])) {
                expect($reviewIds)->toContain($data['review_id']);
                $checked++;
            }

            foreach (['inviter_id', 'approver_id', 'participant_id', 'applicant_id', 'follower_id', 'reporter_id', 'actor_id'] as $actor) {
                if (isset($data[$actor])) {
                    expect($memberIds)->toContain($data[$actor]);
                }
            }

            if (isset($data['action_url'])) {
                expect($data['action_url'])->toBeString()->toStartWith(config('app.url'));
            }
        }

        // How many stories name a subject varies with the shuffle; this pins that they do.
        expect($checked)->toBeGreaterThan(5);
    });

    demoStoryPart('leaves no demo notification behind after the teardown', function () {
        expect(demoStoryNotifications())->not->toBeEmpty();

        $this->artisan('demo:teardown', ['--force' => true])->assertSuccessful();

        expect(DB::table('notifications')->count())->toBe(0);
    });
});

/** @return Illuminate\Support\Collection<int, object> */
function demoStoryEvents()
{
    $users = demoStoryUsers();

    // The badge fixtures are events too; the demo's own are everything else.
    return DB::table('events')
        ->whereIn('organizer_id', $users->pluck('id'))
        ->get()
        ->filter(fn (object $event): bool => ! str_contains((string) $event->name, 'Demo Table Night'))
        ->values();
}

it('offers events a visitor can browse and register for, and removes them with all that hangs off them at teardown', function () {
    demoStoryPart('offers events a visitor can browse and register for, with tables, fees and announcements', function () {
        $events = demoStoryEvents();

        expect($events)->toHaveCount(4)
            ->and($events->pluck('type')->unique()->sort()->values()->all())->toBe(['convention', 'game_day', 'social'])
            ->and($events->where('status', 'registration_open'))->toHaveCount(3)
            ->and($events->where('status', 'published'))->toHaveCount(1);

        foreach ($events as $event) {
            $venue = DB::table('locations')->where('id', $event->location_id)->first();
            $description = json_decode((string) $event->description, true) ?? [];

            // A real place, mirrored honestly, and text worth reading.
            expect($venue)->not->toBeNull()
                ->and($venue->city)->toBe($event->city)
                ->and($venue->is_verified)->toBeTrue()
                ->and($venue->venue_type)->not->toBe('other')
                ->and($event->country)->toBe('DEU')
                ->and($event->venue_name)->toBe(trim((string) $venue->name, ' []TEST'))
                ->and(mb_strlen((string) (json_decode((string) $event->description, true)[array_key_first($description)] ?? '')))->toBeGreaterThan(150)
                ->and(json_decode((string) $event->short_description, true))->toHaveCount(1)
                ->and($event->is_public)->toBeTrue()
                ->and($event->organizer_id)->toBeIn(demoStoryUsers()->pluck('id')->all())
                ->and($event->start_date)->toBeGreaterThan(now()->toDateString());

            // Tables: public games at the venue, on the event's days, hosted by a demo organizer.
            $tables = DB::table('games')->where('event_id', $event->id)->get();
            expect($tables)->toHaveCount(3);

            foreach ($tables as $table) {
                expect($table->location_id)->toBe($event->location_id)
                    ->and($table->status)->toBe('scheduled')
                    ->and($table->visibility)->toBe('public')
                    ->and($table->owner_id)->toBeIn(demoStoryUsers()->pluck('id')->all())
                    ->and(DB::table('game_game_system')->where('game_id', $table->id)->exists())->toBeTrue();

                $startsOn = Carbon\Carbon::parse($table->date_time)->setTimezone(community_timezone())->toDateString();
                expect($startsOn)->toBeGreaterThanOrEqual($event->start_date)
                    ->and($startsOn)->toBeLessThanOrEqual($event->end_date);
            }
        }
    });

    demoStoryPart('gives its events registrations in every state a paid and a free event can have', function () {
        $events = demoStoryEvents();
        $paid = $events->first(fn (object $event): bool => (int) $event->individual_registration_fee > 0);
        $free = $events->first(fn (object $event): bool => (int) $event->individual_registration_fee === 0 && $event->status === 'registration_open');

        expect($paid)->not->toBeNull()->and($paid->is_featured)->toBeTrue()
            ->and($paid->early_bird_discount)->toBe(1500)
            ->and($paid->early_bird_deadline)->not->toBeNull()
            ->and($free)->not->toBeNull();

        $paidRows = DB::table('event_registrations')->where('event_id', $paid->id)->get();
        expect($paidRows->pluck('payment_status')->unique()->sort()->values()->all())->toBe(['paid', 'pending', 'refunded'])
            ->and($paidRows->where('status', 'cancelled'))->not->toBeEmpty()
            ->and($paidRows->firstWhere('payment_status', 'paid')->payment_id)->not->toBeNull();

        $freeRows = DB::table('event_registrations')->where('event_id', $free->id)->get();
        expect($freeRows)->not->toBeEmpty()
            ->and($freeRows->pluck('payment_status')->unique()->all())->toBe(['not_required'])
            ->and($freeRows->pluck('status')->unique()->all())->toBe(['confirmed']);

        foreach ($events as $event) {
            $announcements = DB::table('event_announcements')->where('event_id', $event->id)->get();
            expect($announcements->where('is_published', true)->where('visibility', 'all')->where('is_pinned', true))->toHaveCount(1)
                ->and($announcements->where('visibility', 'registered'))->toHaveCount(1);
        }
    });

    demoStoryPart('shows the events on the listing and on their pages', function () {
        $event = demoStoryEvents()->firstWhere('status', 'registration_open');
        $name = array_values(json_decode((string) $event->name, true))[0];
        $locale = array_key_first(json_decode((string) $event->name, true));

        $this->get("/{$locale}/events")->assertSuccessful()->assertSee($name, false);
        $this->get("/{$locale}/events/{$event->slug}")->assertSuccessful()->assertSee($name, false);

        // Members who registered were told so.
        $types = array_column(demoStoryNotifications(), 'type');

        expect($types)->toContain(EventRegistrationConfirmed::class)
            ->and($types)->toContain(EventAnnouncementPublished::class);
    });

    demoStoryPart('removes the events with everything that hangs off them at teardown', function () {
        $eventIds = demoStoryEvents()->pluck('id');

        $this->artisan('demo:teardown', ['--force' => true])->assertSuccessful();

        expect(DB::table('events')->whereIn('id', $eventIds)->count())->toBe(0)
            ->and(DB::table('event_registrations')->whereIn('event_id', $eventIds)->count())->toBe(0)
            ->and(DB::table('event_announcements')->whereIn('event_id', $eventIds)->count())->toBe(0)
            ->and(DB::table('games')->whereIn('event_id', $eventIds)->count())->toBe(0);
    });
});

/** @return Illuminate\Support\Collection<int, object> */
function demoStoryCampaignIds()
{
    return DB::table('campaigns')->whereIn('owner_id', demoStoryUsers()->pluck('id'))->pluck('id');
}

it('gives campaigns a valid charter, goals, changes, a journal and bulletins, and removes them at teardown', function () {
    demoStoryPart('gives role-playing campaigns a charter that passes the charter rules, countersigned only where the table signed', function () {
        $charters = DB::table('session_zero_surveys')->whereIn('campaign_id', demoStoryCampaignIds())->get();

        expect($charters)->not->toBeEmpty();

        $countersigned = 0;

        foreach ($charters as $charter) {
            $content = json_decode((string) $charter->content, true);
            $version = DB::table('session_zero_survey_versions')->where('session_zero_survey_id', $charter->id)->where('version_number', 1)->first();
            $confirmations = DB::table('session_zero_confirmations')->where('session_zero_survey_version_id', $version?->id)->get();
            $approvedPlayers = DB::table('campaign_participants')->where('campaign_id', $charter->campaign_id)->where('status', 'approved')->where('role', 'player')->count();
            $signedPlayers = $confirmations->where('role', 'participant')->where('status', 'signed')->count();

            // The content is what the charter form would accept, and reads as written for this campaign.
            expect(Validator::make($content, CharterContent::rules())->fails())->toBeFalse()
                ->and($charter->status)->toBe('active')
                ->and($charter->uuid)->toBeString()
                ->and(mb_strlen($content['overview']['pitch']))->toBeGreaterThan(60)
                ->and($content['overview']['pitch'])->not->toContain(DemoSeedCommand::MARKER)
                ->and($version)->not->toBeNull()
                // A JSON column may return its keys in another order than it wrote them.
                ->and(json_decode((string) $version->content, true))->toEqual($content)
                ->and($version->published_at)->not->toBeNull()
                ->and($confirmations->where('role', 'gm'))->toHaveCount($signedPlayers >= $approvedPlayers && $approvedPlayers > 0 ? 1 : 0)
                ->and($signedPlayers)->toBeLessThanOrEqual($approvedPlayers)
                ->and($confirmations->contains(fn (object $confirmation): bool => $confirmation->status === 'pending_reagreement'))->toBe($signedPlayers < $approvedPlayers);

            foreach ($confirmations->where('status', 'signed') as $signed) {
                $attestations = json_decode((string) $signed->attestations, true);
                // A JSON column may return its keys in another order than it wrote them.
                $keys = array_keys($attestations);
                sort($keys);

                $expectedKeys = ['ai_tools', 'logistics', 'policies', 'read_attestation', 'safety'];

                expect($signed->confirmed_at)->not->toBeNull()
                    ->and($keys)->toEqual($expectedKeys)
                    ->and($attestations)->toEqual(array_fill_keys($expectedKeys, true));
            }

            if ($confirmations->where('role', 'gm')->isNotEmpty()) {
                $countersigned++;
            }
        }

        expect($countersigned)->toBeGreaterThan(0);
    });

    demoStoryPart('gives campaigns goals, character changes and a journal with more than recaps', function () {
        $campaignIds = demoStoryCampaignIds();
        $goals = DB::table('campaign_goals')->whereIn('campaign_id', $campaignIds)->get();
        $changes = DB::table('character_state_changes')->whereIn('campaign_id', $campaignIds)->get();
        $journal = DB::table('campaign_journal_entries')->whereIn('campaign_id', $campaignIds)->get();

        expect($goals)->not->toBeEmpty()
            ->and($changes)->not->toBeEmpty()
            ->and($journal->pluck('kind')->unique()->sort()->values()->all())->toBe(['in_character', 'prep_note', 'recap']);

        foreach ($goals as $goal) {
            expect(mb_strlen((string) $goal->title))->toBeGreaterThan(8)
                ->and($goal->title)->not->toContain(DemoSeedCommand::MARKER);

            if (in_array($goal->status, ['achieved', 'failed'], true)) {
                // A goal was settled at a game of its own campaign.
                expect(DB::table('games')->where('id', $goal->status_changed_at_game_id)->where('campaign_id', $goal->campaign_id)->exists())->toBeTrue();
            } else {
                expect($goal->status_changed_at_game_id)->toBeNull();
            }
        }

        foreach ($changes as $change) {
            expect(in_array($change->change_type, ['progression', 'item', 'condition', 'note'], true))->toBeTrue()
                ->and(mb_strlen((string) $change->delta))->toBeGreaterThan(4)
                ->and(DB::table('campaign_participants')->where('id', $change->participant_id)->where('campaign_id', $change->campaign_id)->exists())->toBeTrue()
                ->and(DB::table('games')->where('id', $change->game_id)->where('status', 'completed')->exists())->toBeTrue();
        }

        expect($journal->where('kind', 'in_character')->pluck('visibility')->unique()->all())->toBe(['players'])
            ->and($journal->where('kind', 'prep_note')->pluck('visibility')->unique()->all())->toBe(['gms'])
            ->and($journal->where('kind', 'recap')->pluck('visibility')->unique()->all())->toBe(['players']);
    });

    demoStoryPart('pins host bulletins on scheduled games and epilogues on finished one-shots', function () {
        $users = demoStoryUsers()->pluck('id');
        $bulletins = DB::table('game_bulletins')
            ->whereIn('game_id', DB::table('games')->whereIn('owner_id', $users)->pluck('id'))
            ->get();

        expect($bulletins)->not->toBeEmpty()
            ->and($bulletins->where('is_pinned', true))->not->toBeEmpty();

        foreach ($bulletins as $bulletin) {
            $game = DB::table('games')->where('id', $bulletin->game_id)->first();

            // The rule the board enforces: the host posts on a scheduled game, host or player on a finished one-shot.
            if ($game->status === 'scheduled') {
                expect($bulletin->user_id)->toBe($game->owner_id);
            } else {
                expect($game->status)->toBe('completed')
                    ->and($game->campaign_id)->toBeNull()
                    ->and(DB::table('game_participants')->where('game_id', $game->id)->where('user_id', $bulletin->user_id)->where('status', 'approved')->exists())->toBeTrue();
            }

            expect($users)->toContain($bulletin->user_id)
                ->and(mb_strlen((string) $bulletin->content))->toBeGreaterThan(12);
        }

        // One pinned bulletin per game.
        expect($bulletins->where('is_pinned', true)->pluck('game_id')->unique()->count())->toBe($bulletins->where('is_pinned', true)->count());
    });

    demoStoryPart('removes charters, goals, changes and bulletins at teardown', function () {
        $campaignIds = demoStoryCampaignIds();
        $gameIds = DB::table('games')->whereIn('campaign_id', $campaignIds)->orWhereIn('owner_id', demoStoryUsers()->pluck('id'))->pluck('id');

        $this->artisan('demo:teardown', ['--force' => true])->assertSuccessful();

        expect(DB::table('session_zero_surveys')->whereIn('campaign_id', $campaignIds)->count())->toBe(0)
            ->and(DB::table('session_zero_survey_versions')->count())->toBe(0)
            ->and(DB::table('session_zero_confirmations')->count())->toBe(0)
            ->and(DB::table('campaign_goals')->count())->toBe(0)
            ->and(DB::table('character_state_changes')->count())->toBe(0)
            ->and(DB::table('game_bulletins')->count())->toBe(0)
            ->and(DB::table('campaign_journal_entries')->count())->toBe(0)
            // The billing tables have no foreign key: only the teardown removes them.
            ->and(DB::table('team_members')->count())->toBe(0)
            ->and(DB::table('teams')->count())->toBe(0)
            ->and(DB::table('subscription_items')->count())->toBe(0)
            ->and(DB::table('subscriptions')->count())->toBe(0)
            ->and(DB::table('transactions')->count())->toBe(0)
            ->and(DB::table('customers')->count())->toBe(0)
            ->and(DB::table('local_subscriptions')->count())->toBe(0);
    });
});

it('gives every demo game master exactly one membership, and shows each kind its own page and portal', function () {
    demoStoryPart('gives every demo game master exactly one membership, of a kind the application knows', function () {
        $gmIds = DB::table('gm_profiles')->whereIn('user_id', demoStoryUsers()->pluck('id'))->pluck('user_id')->all();
        $paid = DB::table('subscriptions')->whereIn('billable_id', $gmIds)->get();
        $local = DB::table('local_subscriptions')->whereIn('user_id', $gmIds)->get();

        // Paid members through Paddle: --subscribers of the game masters, on the
        // "default" subscription, addressed by the morph alias like every other row.
        expect($paid)->toHaveCount(6)
            ->and($paid->pluck('type')->unique()->all())->toBe(['default'])
            ->and($paid->pluck('status')->unique()->all())->toBe(['active'])
            ->and($paid->pluck('billable_type')->unique()->all())->toBe([(new User)->getMorphClass()])
            ->and(DB::table('customers')->whereIn('billable_id', $paid->pluck('billable_id'))->count())->toBe(6);

        $planPrices = DB::table('membership_types')->where('type', 'paddle')->whereJsonContains('metadata->gm_plan', true)->pluck('price_cents')->map(fn ($cents) => (int) $cents)->all();

        foreach ($paid as $subscription) {
            expect(DB::table('subscription_items')->where('subscription_id', $subscription->id)->count())->toBe(1);

            $transactions = DB::table('transactions')->where('paddle_subscription_id', $subscription->paddle_id)->orderBy('billed_at')->get();

            // One transaction per billing date since the start (three to six on
            // the monthly plan — the start date is the first — and one on the
            // annual one), none in the future, each for an advertised plan price
            // with VAT inside it.
            expect($transactions->count())->toBeGreaterThanOrEqual(1)
                ->and($transactions->count())->toBeLessThanOrEqual(6)
                ->and($transactions->last()->billed_at)->toBeLessThanOrEqual(now()->format('Y-m-d H:i:s'));

            foreach ($transactions as $transaction) {
                expect($transaction->status)->toBe('completed')
                    ->and($transaction->currency)->toBe('EUR')
                    ->and($transaction->invoice_number)->toMatch('/^\d{2}-\d{7}$/')
                    ->and($planPrices)->toContain((int) round((float) $transaction->total * 100))
                    ->and((float) $transaction->tax)->toBeGreaterThan(0.0)
                    ->and((float) $transaction->tax)->toBeLessThan((float) $transaction->total);
            }
        }

        // Local subscriptions sit on the local plan only — what /membership
        // activates — never on a paid plan (the old seeder's mistake).
        $localPlanTypes = DB::table('local_subscriptions')->whereIn('local_subscriptions.user_id', $gmIds)
            ->join('membership_types', 'membership_types.id', '=', 'local_subscriptions.membership_type_id')
            ->distinct()->pluck('membership_types.type')->all();
        expect($localPlanTypes)->toBe(['local'])
            // One game master in twenty holds a comp grant with the admin's reason.
            ->and($local->where('source', 'comp')->count())->toBe(3)
            ->and($local->where('source', 'self_serve')->count())->toBe(51)
            ->and($local->where('status', 'active')->count())->toBe($local->count());

        foreach ($local as $subscription) {
            expect($subscription->reason !== null)->toBe($subscription->source === 'comp');
        }

        // With a membership, the game-master features are on: the role and the
        // membership go together (GmRoleService::isGmActive).
        foreach (DB::table('gm_profiles')->whereIn('user_id', array_slice($gmIds, 0, 5))->pluck('user_id') as $gmId) {
            expect(app(GmRoleService::class)->isGmActive(User::findOrFail($gmId)))->toBeTrue();
        }

        // Every game master holds exactly one membership, and nobody holds two.
        $paidUserIds = $paid->pluck('billable_id')->all();

        foreach ($gmIds as $gmId) {
            $memberships = (int) in_array($gmId, $paidUserIds, true) + $local->where('user_id', $gmId)->where('status', 'active')->count();
            expect($memberships)->toBe(1);
        }
    });

    demoStoryPart('shows a paid member the paid membership page and portal, and a local member the local card', function () {
        $gmIds = demoStoryUsers()->pluck('id')->all();

        $paidMember = User::findOrFail(DB::table('subscriptions')->whereIn('billable_id', $gmIds)->value('billable_id'));

        Livewire::actingAs($paidMember)->test(MembershipPage::class)
            ->assertOk()
            ->assertViewHas('subscription', fn ($subscription) => $subscription !== null && $subscription->active());

        Livewire::actingAs($paidMember)->test(BillingPortal::class)
            ->assertOk()
            ->assertViewHas('subscription', fn ($subscription) => $subscription !== null && $subscription->active())
            ->assertViewHas('transactions', fn ($transactions) => $transactions->count() >= 1);

        $compMember = User::findOrFail(DB::table('local_subscriptions')->whereIn('user_id', $gmIds)->where('source', 'comp')->value('user_id'));

        Livewire::actingAs($compMember)->test(BillingPortal::class)
            ->assertOk()
            ->assertViewHas('subscription', fn ($subscription) => $subscription === null)
            ->assertViewHas('gmSubscription', fn ($gmSubscription) => $gmSubscription !== null && $gmSubscription->isComp());

        $freeMember = User::findOrFail(DB::table('local_subscriptions')->whereIn('user_id', $gmIds)->where('source', 'self_serve')->value('user_id'));

        Livewire::actingAs($freeMember)->test(BillingPortal::class)
            ->assertOk()
            ->assertViewHas('gmSubscription', fn ($gmSubscription) => $gmSubscription !== null && ! $gmSubscription->isComp())
            ->assertViewHas('gmBenefitsActive', true);
    });
});

it('fields a few league-style teams with a captain and players from the same hub, all demo members', function () {
    $teams = DB::table('teams')->where('name', 'like', '%'.DemoSeedCommand::MARKER.'%')->get();

    expect($teams)->toHaveCount(3);

    $demoUserIds = demoStoryUsers()->pluck('id')->all();
    $seats = DB::table('team_members')->count();

    foreach ($teams as $team) {
        $members = DB::table('team_members')->where('team_id', $team->id)->get();
        $captains = $members->where('role', 'captain');

        expect(count($members))->toBeGreaterThanOrEqual(3)
            ->and(count($members))->toBeLessThanOrEqual(9)
            ->and($captains)->toHaveCount(1)
            ->and($captains->first()->user_id)->toBe($team->created_by)
            ->and($members->where('status', 'active')->count())->toBe(count($members))
            ->and($members->pluck('jersey_number')->filter()->all())->toBe([])
            ->and($members->pluck('position')->filter()->all())->toBe([])
            ->and($members->pluck('invited_by')->where(fn ($invitedBy) => $invitedBy !== null)->unique()->values()->all())->toBe([$team->created_by])
            ->and($team->country)->toBe('DEU')
            ->and($team->founded_year)->toMatch('/^\d{4}$/')
            ->and(json_decode((string) $team->description, true))->toHaveKeys(['en', 'de']);

        foreach ($members as $member) {
            expect($demoUserIds)->toContain($member->user_id)
                ->and(DB::table('users')->where('id', $member->user_id)->value('home_city_id'))->toBe(DB::table('users')->where('id', $team->created_by)->value('home_city_id'));
        }
    }

    // Nobody sits on two teams.
    expect(DB::table('team_members')->count())->toBe($seats)
        ->and(DB::table('team_members')->distinct()->count('user_id'))->toBe($seats);
});
