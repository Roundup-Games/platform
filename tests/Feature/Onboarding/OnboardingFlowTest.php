<?php

use App\Enums\ContentLanguage;
use App\Enums\HomeAreaPrecision;
use App\Livewire\Components\AreaPicker;
use App\Livewire\Onboarding\SetHomeArea;
use App\Models\City;
use App\Models\CityCell;
use App\Models\Location;
use App\Models\User;
use App\Services\HomeAreaService;
use App\Services\PostHogClient;
use App\Services\PostHogConsentChecker;
use App\Support\DiscordJoinIntent;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Helpers\TestablePostHogClient;
use Tests\Traits\CapturesLogRecords;

uses(CapturesLogRecords::class);

//
// Onboarding (M086/S04-T02): one skippable area screen (D353).
//
// Two components share the work. AreaPicker (S04-T01) writes the area and
// dispatches `area-set` { precision, source, hintSource } or `area-skipped`
// { hintSource }. Livewire 4 relays a child's dispatch through the browser,
// so the page hears of it in a SECOND request, and that request finishes
// onboarding.
//
// The tests under "the real flow" make those requests against the real
// update endpoint, with the snapshots the rendered page carries — nothing
// about the hand-off is simulated. The rest drive one component at a time.
// Anything a member must see or click is asserted on rendered HTML, never on
// a state flag (KNOWLEDGE L417); wording is pinned through __(), never as a
// literal (K004).
//
// Cell u33d9 is a Berlin cell (cell centre 52.4926758/13.4252930).
//

beforeEach(function () {
    // Every file whose tests write two fixed registry keys takes this lock (tests/Pest.php).
    serializeCityRegistryWrites();
    Queue::fake();
    $this->captureLogRecords();
});

/** Berlin as the registry holds it (D359): OSM relation 62422 with its centroid. */
function onboardingBerlin(): City
{
    return createHubCity('Berlin', 52.5173885, 13.3951309, [
        'osm_type' => 'R',
        'osm_id' => 62422,
        'osm_class' => 'boundary',
        'wikidata_id' => 'Q64',
    ]);
}

/** A member whose onboarding is pending and who holds no area. */
function onboardingMember(): User
{
    return User::factory()->create(['profile_complete' => false]);
}

/** Fail the test on any request at all. */
function onboardingRefuseEveryRequest(): void
{
    Http::fake(function (HttpRequest $request): never {
        throw new RuntimeException('The area screen made a request: '.$request->method().' '.$request->uri());
    });
}

/**
 * Answer the two Nominatim lookups a device cell costs — its city (zoom=10)
 * and its district (zoom=13) — and fail the test on anything else. ONE
 * callback: a second Http::fake() never replaces the first (KNOWLEDGE L417).
 *
 * @param  array<string, mixed>  $city
 * @param  array<string, mixed>  $district
 */
function onboardingFakeNominatim(array $city, array $district): void
{
    Http::fake(function (HttpRequest $request) use ($city, $district) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        if (str_ends_with($path, '/reverse')) {
            return match ($query['zoom'] ?? null) {
                '10' => Http::response($city, 200),
                '13' => Http::response($district, 200),
                default => throw new RuntimeException('Unexpected zoom on the area screen: '.$request->uri()),
            };
        }

        throw new RuntimeException('Unexpected request on the area screen: '.$request->method().' '.$request->uri());
    });
}

/**
 * Analytics on, with the recording client and consent granted — the fake the
 * tests under tests/Feature/PostHog use.
 */
function onboardingEnableAnalytics(): TestablePostHogClient
{
    Config::set('posthog.enabled', true);
    Config::set('posthog.api_key', 'phc_test_key');

    $client = new TestablePostHogClient;
    app()->instance(PostHogClient::class, $client);

    $checker = test()->mock(PostHogConsentChecker::class);
    $checker->shouldReceive('hasAnalyticsConsent')->andReturn(true);
    app()->instance(PostHogConsentChecker::class, $checker);

    return $client;
}

/** @return list<string> */
function onboardingEvents(TestablePostHogClient $client): array
{
    return array_column($client->capturedCalls, 'event');
}

/** @return list<array<string, mixed>> */
function onboardingProperties(TestablePostHogClient $client): array
{
    return array_column($client->capturedCalls, 'properties');
}

/**
 * The area screen as a member receives it.
 *
 * @param  array<string, mixed>  $session
 */
function onboardingPage(User $member, string $locale = 'en', array $session = []): TestResponse
{
    return test()->actingAs($member)->withSession($session)->get("/{$locale}/onboarding");
}

/**
 * The snapshot a rendered page carries for one named component — what the
 * browser posts back on an update.
 */
function onboardingSnapshot(string $html, string $component): string
{
    preg_match_all('/wire:snapshot="([^"]*)"/', $html, $matches);

    foreach ($matches[1] as $snapshot) {
        $snapshot = html_entity_decode($snapshot, ENT_QUOTES);
        $memo = (array) (json_decode($snapshot, true)['memo'] ?? []);

        if (($memo['name'] ?? null) === $component) {
            return $snapshot;
        }
    }

    throw new RuntimeException("The page carries no {$component} component.");
}

/**
 * One Livewire update request, as the browser makes it: a component's
 * snapshot, one call, the real endpoint and middleware.
 *
 * @param  list<mixed>  $params
 * @return array{snapshot: string, effects: array<string, mixed>}
 */
function onboardingUpdate(User $member, string $snapshot, string $method, array $params = []): array
{
    $response = test()->actingAs($member)
        ->withHeaders(['X-Livewire' => 'true'])
        ->postJson(route('default-livewire.update'), [
            'components' => [[
                'snapshot' => $snapshot,
                'updates' => [],
                'calls' => [['path' => '', 'method' => $method, 'params' => $params]],
            ]],
        ]);

    $response->assertOk();

    return $response->json('components.0');
}

/**
 * A browser event a component listens for, or a dispatch another component
 * relayed to it.
 *
 * @param  array<string, mixed>  $params
 */
function onboardingDispatch(User $member, string $snapshot, string $event, array $params): array
{
    return onboardingUpdate($member, $snapshot, '__dispatch', [$event, $params]);
}

/**
 * Finish the area screen on Skip and assert the member is sent to the
 * destination that stayed parked for it — and that it is consumed there.
 */
function onboardingSkipLandsOnParkedDestination(User $member, string $destination = '/en/games/some-shared-game'): void
{
    $page = onboardingPage($member, 'en')->assertOk()->getContent();
    $skip = onboardingUpdate($member, onboardingSnapshot($page, 'components.area-picker'), 'skip');
    $done = onboardingDispatch($member, onboardingSnapshot($page, 'onboarding.set-home-area'), 'area-skipped', $skip['effects']['dispatches'][0]['params']);

    expect($done['effects']['redirect'])->toBe($destination)
        ->and(session('url.intended'))->toBeNull();
}

// ═══════════════════════════════════════════════════════════
// THE REAL FLOW: the page, then the picker's request, then the page's
// ═══════════════════════════════════════════════════════════

describe('the real flow', function () {
    it('is one screen: where the member plays, with Skip, and none of the fields the wizard asked for', function () {
        $berlin = onboardingBerlin();
        onboardingRefuseEveryRequest();

        $response = onboardingPage(onboardingMember())->assertOk();
        $html = $response->getContent();

        expect($html)->toContain(__('location.heading_where_do_you_play', [], 'en'))
            ->toContain(__('location.content_area_reason', [], 'en'))
            ->toContain(__('location.action_skip_for_now', [], 'en'))
            ->toContain('data-area-state="list"')
            ->toContain('wire:click="chooseHub(\''.$berlin->id.'\')"');

        // The old inputs — city, address, gender, its consent, pronouns, slug, phone — and their labels.
        foreach (['city', 'address', 'phone', 'gender', 'gender_consent', 'pronouns', 'slug'] as $id) {
            $response->assertDontSeeHtml('id="'.$id.'"');
        }

        foreach ([__('location.field_address'), __('common.field_gender'), __('profile.field_username')] as $label) {
            $response->assertDontSee($label);
        }
    });

    it('ships the Livewire script config ahead of the bundled runtime, without which no button on the screen works', function () {
        onboardingRefuseEveryRequest();

        $html = onboardingPage(onboardingMember())->assertOk()->getContent();

        // Asset injection is off and the runtime is bundled (config/livewire.php, and the note
        // in layouts/app.blade.php). Without the config on the page the bundle starts Livewire
        // itself on DOMContentLoaded — a second time after its own Livewire.start() — and Alpine
        // dies with "Cannot redefine property: $persist": every wire:click is dead, Skip and
        // Confirm included. Only a browser sees that (e2e/onboarding.spec.ts does); this pins
        // the page's half at the HTTP level.
        $config = strpos($html, 'window.livewireScriptConfig =');
        $bundle = strpos($html, '<script type="module"');

        expect($config)->not->toBeFalse()
            ->and($bundle)->not->toBeFalse()
            ->and($config)->toBeLessThan($bundle);
    });

    it('lands the member on the dashboard after one tap on the suggestion', function () {
        $berlin = onboardingBerlin();
        CityCell::query()->create(['geohash' => 'u33d9', 'city_id' => $berlin->id]);
        $member = onboardingMember();
        $client = onboardingEnableAnalytics();
        onboardingRefuseEveryRequest();

        $page = onboardingPage($member)->assertOk()->getContent();
        $locations = Location::query()->count();

        // The browser hands over the cached device cell: the suggestion renders, still unconfirmed.
        $cell = onboardingDispatch($member, onboardingSnapshot($page, 'components.area-picker'), 'guest-cell-updated', ['cell' => 'u33d9', 'source' => 'browser']);

        expect($cell['effects']['html'])
            ->toContain('data-area-state="suggestion"')
            ->toContain(__('location.action_yes_area', ['area' => __('location.content_area_hub', ['city' => 'Berlin'], 'en')], 'en'));
        expect($member->fresh()->hasHomeArea())->toBeFalse();

        // One tap. The picker writes the area and tells the page; onboarding is not finished yet.
        $confirm = onboardingUpdate($member, $cell['snapshot'], 'confirm');

        expect($confirm['effects']['dispatches'])->toBe([[
            'name' => 'area-set',
            'params' => ['precision' => 'hub', 'source' => 'declared', 'hintSource' => 'device_cell'],
        ]]);

        $stored = $member->fresh();
        expect($stored->profile_complete)->toBeFalse()
            ->and($stored->homeArea()?->precision)->toBe(HomeAreaPrecision::Hub)
            ->and($stored->homeArea()?->cityName())->toBe('Berlin')
            ->and(Location::query()->count())->toBe($locations);

        // The browser relays the event to the page: onboarding finishes.
        $done = onboardingDispatch($member, onboardingSnapshot($page, 'onboarding.set-home-area'), 'area-set', $confirm['effects']['dispatches'][0]['params']);

        expect($done['effects']['redirect'])->toBe('/en/dashboard')
            ->and($member->fresh()->profile_complete)->toBeTrue()
            ->and(onboardingEvents($client))->toBe(['onboarding.area_shown', 'onboarding.area_confirmed', 'onboarding.completed'])
            ->and(onboardingProperties($client))->toBe([
                ['hint_source' => null],
                ['precision' => 'hub', 'source' => 'declared'],
                ['area_set' => true],
            ])
            ->and($client->capturedCalls[0]['distinctId'])->toBe($member->id);

        // …and the dashboard lets them in.
        test()->actingAs($member->fresh())->get('/en/dashboard')->assertOk();
    })->group('smoke');

    it('finishes onboarding on Skip and lands on the dashboard, where the area is asked again', function () {
        $member = onboardingMember();
        $client = onboardingEnableAnalytics();
        onboardingRefuseEveryRequest();

        $page = onboardingPage($member)->assertOk()->getContent();
        expect($page)->toContain(__('location.action_skip_for_now', [], 'en'));

        $skip = onboardingUpdate($member, onboardingSnapshot($page, 'components.area-picker'), 'skip');

        expect($skip['effects']['dispatches'])->toBe([['name' => 'area-skipped', 'params' => ['hintSource' => null]]])
            ->and($member->fresh()->profile_complete)->toBeFalse();

        $done = onboardingDispatch($member, onboardingSnapshot($page, 'onboarding.set-home-area'), 'area-skipped', $skip['effects']['dispatches'][0]['params']);

        expect($done['effects']['redirect'])->toBe('/en/dashboard');

        $fresh = $member->fresh();
        expect($fresh->profile_complete)->toBeTrue()
            ->and($fresh->profile_version)->toBe(1)
            ->and($fresh->profile_updated_at)->not->toBeNull()
            ->and($fresh->hasHomeArea())->toBeFalse()
            ->and(onboardingEvents($client))->toBe(['onboarding.area_shown', 'onboarding.area_skipped', 'onboarding.completed'])
            ->and(onboardingProperties($client))->toBe([
                ['hint_source' => null],
                ['hint_source' => null],
                ['area_set' => false],
            ]);

        // The re-ask's target: a skipper finished onboarding, so the dashboard lets them in (D353).
        test()->actingAs($fresh)->get('/en/dashboard')->assertOk();
    })->group('smoke');

    it('finishes in the member\'s language: a German page lands on the German dashboard', function () {
        $member = onboardingMember();
        onboardingRefuseEveryRequest();

        $page = onboardingPage($member, 'de')->assertOk()->getContent();
        expect($page)->toContain(__('location.heading_where_do_you_play', [], 'de'));

        $skip = onboardingUpdate($member, onboardingSnapshot($page, 'components.area-picker'), 'skip');
        $done = onboardingDispatch($member, onboardingSnapshot($page, 'onboarding.set-home-area'), 'area-skipped', $skip['effects']['dispatches'][0]['params']);

        expect($done['effects']['redirect'])->toBe('/de/dashboard')
            ->and($member->fresh()->preferred_language)->toBe(ContentLanguage::De);
    });

    it('lands the member on their game after the area screen when a Discord join intent is waiting', function () {
        $member = onboardingMember();
        $gameId = Str::uuid()->toString();
        onboardingRefuseEveryRequest();

        $page = onboardingPage($member, 'en', [
            DiscordJoinIntent::KEY => ['game_id' => $gameId, 'set_at' => now()->getTimestamp()],
            // A share-link destination is parked too: the join intent is the later, more explicit promise.
            'url.intended' => '/en/games/some-other-game',
        ])->assertOk()->getContent();

        $skip = onboardingUpdate($member, onboardingSnapshot($page, 'components.area-picker'), 'skip');
        $done = onboardingDispatch($member, onboardingSnapshot($page, 'onboarding.set-home-area'), 'area-skipped', $skip['effects']['dispatches'][0]['params']);

        expect($done['effects']['redirect'])->toBe(rtrim((string) config('app.url'), '/').'/en/dashboard/games/'.$gameId.'?discord_join=1')
            ->and(session(DiscordJoinIntent::KEY))->toBeNull()
            ->and(session('url.intended'))->toBe('/en/games/some-other-game');
    });

    it('lands the member on their share-link destination after the area screen', function () {
        $member = onboardingMember();
        onboardingRefuseEveryRequest();

        $page = onboardingPage($member, 'en', ['url.intended' => '/en/games/some-shared-game'])->assertOk()->getContent();

        $skip = onboardingUpdate($member, onboardingSnapshot($page, 'components.area-picker'), 'skip');
        $done = onboardingDispatch($member, onboardingSnapshot($page, 'onboarding.set-home-area'), 'area-skipped', $skip['effects']['dispatches'][0]['params']);

        expect($done['effects']['redirect'])->toBe('/en/games/some-shared-game')
            ->and(session('url.intended'))->toBeNull();
    });

    it('keeps the share-link destination parked when a member who signs in with a password still has to finish onboarding', function () {
        $member = onboardingMember();
        onboardingRefuseEveryRequest();

        // Password sign-in of a member whose onboarding is pending goes to the
        // area screen — not to the parked destination — and leaves it parked.
        test()->withSession(['url.intended' => '/en/games/some-shared-game'])
            ->post('/en/login', ['email' => $member->email, 'password' => 'password'])
            ->assertRedirect(route('onboarding.index'));

        expect(session('url.intended'))->toBe('/en/games/some-shared-game');

        // Finishing the area screen then lands the member where they asked to go.
        onboardingSkipLandsOnParkedDestination($member);
    });

    it('keeps the share-link destination parked when a member verifies their email before finishing onboarding', function () {
        $member = User::factory()->unverified()->create(['profile_complete' => false]);
        onboardingRefuseEveryRequest();

        // Clicking the verification link of a member whose onboarding is
        // pending goes to the area screen — not to the parked destination —
        // and leaves it parked.
        test()->withSession(['url.intended' => '/en/games/some-shared-game'])
            ->actingAs($member)
            ->get(URL::signedRoute('verification.verify', [
                'id' => $member->getKey(),
                'hash' => sha1($member->getEmailForVerification()),
            ]))
            ->assertRedirect(route('onboarding.index'));

        expect($member->fresh()->hasVerifiedEmail())->toBeTrue()
            ->and(session('url.intended'))->toBe('/en/games/some-shared-game');

        // Finishing the area screen then lands the member where they asked to go.
        onboardingSkipLandsOnParkedDestination($member);
    });

    // M086/S10-T01: the two other verification routes answer a verified member
    // with a redirect too. Both go through the one post-authentication redirect,
    // so neither consumes the parked destination before the area screen.

    it('keeps the share-link destination parked when a verified member opens the verification notice before finishing onboarding', function () {
        $member = User::factory()->create(['profile_complete' => false]);
        onboardingRefuseEveryRequest();

        // A verified member whose onboarding is pending can still reach the
        // notice (a bookmark, a link in the auth layout). It sends them to the
        // area screen — not to the parked destination — and leaves it parked.
        test()->withSession(['url.intended' => '/en/games/some-shared-game'])
            ->actingAs($member)
            ->get('/en/verify-email')
            ->assertRedirect(route('onboarding.index'));

        expect(session('url.intended'))->toBe('/en/games/some-shared-game');

        // Finishing the area screen then lands the member where they asked to go.
        onboardingSkipLandsOnParkedDestination($member);
    });

    it('keeps the share-link destination parked when a verified member re-sends the verification mail before finishing onboarding', function () {
        $member = User::factory()->create(['profile_complete' => false]);
        onboardingRefuseEveryRequest();
        Notification::fake();

        // Re-sending the verification link answers a member who is verified
        // already with a redirect — the area screen while onboarding is
        // pending, never the parked destination — and sends nothing.
        test()->withSession(['url.intended' => '/en/games/some-shared-game'])
            ->actingAs($member)
            ->post('/en/email/verification-notification')
            ->assertRedirect(route('onboarding.index'));

        Notification::assertNothingSent();
        expect(session('url.intended'))->toBe('/en/games/some-shared-game');

        // Finishing the area screen then lands the member where they asked to go.
        onboardingSkipLandsOnParkedDestination($member);
    });

    it('still shows the notice to a member whose e-mail is not verified and leaves the parked destination alone', function () {
        $member = User::factory()->unverified()->create(['profile_complete' => false]);
        Notification::fake();

        // Unverified: the notice renders, and neither it nor the resend
        // touches the parked destination — only the redirect branch above
        // could.
        test()->withSession(['url.intended' => '/en/games/some-shared-game'])
            ->actingAs($member)
            ->get('/en/verify-email')
            ->assertOk()
            ->assertSee(__('emails.field_verify_email'));

        expect(session('url.intended'))->toBe('/en/games/some-shared-game');

        test()->actingAs($member)
            ->post('/en/email/verification-notification')
            ->assertSessionHas('status', 'verification-link-sent');

        Notification::assertSentTo($member, VerifyEmail::class);
        expect(session('url.intended'))->toBe('/en/games/some-shared-game');
    });

    it('keeps the share-link destination parked when a member confirms their password before finishing onboarding', function () {
        $member = User::factory()->create(['profile_complete' => false]);
        onboardingRefuseEveryRequest();

        // Password confirmation is an authentication step too: a verified
        // redirect from it goes to the area screen first and leaves the
        // parked destination alone.
        test()->withSession(['url.intended' => '/en/games/some-shared-game'])
            ->actingAs($member)
            ->post('/en/confirm-password', ['password' => 'password'])
            ->assertRedirect(route('onboarding.index'));

        expect(session('url.intended'))->toBe('/en/games/some-shared-game');

        // Finishing the area screen then lands the member where they asked to go.
        onboardingSkipLandsOnParkedDestination($member);
    });

    it('parks the page a signed-in member asks for while onboarding is pending, and lands them on it after the area screen', function () {
        $member = onboardingMember();
        onboardingRefuseEveryRequest();

        // Signed in, area screen not finished, and following a share link. The
        // auth wall parks the page for a guest; the gate now parks it for this
        // member too — query string and all — instead of dropping it.
        test()->actingAs($member)
            ->get('/en/dashboard?from=share-link')
            ->assertRedirect(route('onboarding.index'));

        expect(session('url.intended'))->toBe('/en/dashboard?from=share-link');

        onboardingSkipLandsOnParkedDestination($member, '/en/dashboard?from=share-link');
    });

    it('parks a page request only: a request that is not a page leaves what is parked alone', function () {
        $member = onboardingMember();
        onboardingRefuseEveryRequest();

        // A JSON call has no page to come back to: it meets the gate, but it
        // neither parks itself nor replaces the destination already parked.
        test()->withSession(['url.intended' => '/en/games/some-shared-game'])
            ->actingAs($member)
            ->getJson('/en/dashboard?from=api')
            ->assertRedirect(route('onboarding.index'));

        expect(session('url.intended'))->toBe('/en/games/some-shared-game');
    });

    it('counts a double tap on Skip once', function () {
        $client = onboardingEnableAnalytics();
        $member = onboardingMember();
        onboardingRefuseEveryRequest();

        $page = onboardingPage($member)->assertOk()->getContent();
        $skip = onboardingUpdate($member, onboardingSnapshot($page, 'components.area-picker'), 'skip');
        $event = ['area-skipped', $skip['effects']['dispatches'][0]['params']];

        $first = onboardingDispatch($member, onboardingSnapshot($page, 'onboarding.set-home-area'), ...$event);
        $second = onboardingDispatch($member, $first['snapshot'], ...$event);

        expect($first['effects']['redirect'])->toBe('/en/dashboard')
            ->and($second['effects'])->not->toHaveKey('redirect')
            ->and($member->fresh()->profile_version)->toBe(1)
            ->and(onboardingEvents($client))->toBe(['onboarding.area_shown', 'onboarding.area_skipped', 'onboarding.completed']);
    });

    it('finishes nothing on an area-set for which no area is on record', function () {
        $client = onboardingEnableAnalytics();
        $member = onboardingMember();
        onboardingRefuseEveryRequest();

        $page = onboardingPage($member)->assertOk()->getContent();

        $forged = onboardingDispatch($member, onboardingSnapshot($page, 'onboarding.set-home-area'), 'area-set', ['precision' => 'neighborhood', 'source' => 'browser', 'hintSource' => null]);

        expect($forged['effects'])->not->toHaveKey('redirect')
            ->and($member->fresh()->profile_complete)->toBeFalse()
            ->and(onboardingEvents($client))->toBe(['onboarding.area_shown']);
    });

    it('captures onboarding.area_shown once per session', function () {
        $client = onboardingEnableAnalytics();
        $member = onboardingMember();
        onboardingRefuseEveryRequest();

        // A reload does not count a second time.
        onboardingPage($member)->assertOk();
        onboardingPage($member)->assertOk();

        expect($client->capturedCalls)->toHaveCount(1)
            ->and($client->capturedCalls[0]['event'])->toBe('onboarding.area_shown')
            ->and($client->capturedCalls[0]['properties'])->toBe(['hint_source' => null])
            ->and($client->capturedCalls[0]['distinctId'])->toBe($member->id);
    });

    it('reports what hinted the member', function (array $headers, array $attributes, ?string $hintSource) {
        onboardingBerlin();
        $client = onboardingEnableAnalytics();
        onboardingRefuseEveryRequest();
        $member = User::factory()->create(['profile_complete' => false, ...$attributes]);

        test()->actingAs($member)->withHeaders($headers)->get('/en/onboarding')->assertOk();

        expect($client->capturedCalls[0]['properties'])->toBe(['hint_source' => $hintSource]);
    })->with([
        'the country the request came from' => [['CF-IPCountry' => 'DE'], [], 'ip_country'],
        'the timezone when no country is known' => [[], ['timezone' => 'Europe/Berlin'], 'timezone'],
        'nothing when neither is' => [[], ['timezone' => 'UTC'], null],
    ]);
});

// ═══════════════════════════════════════════════════════════
// WHAT FINISHING ONBOARDING WRITES AND REPORTS
// ═══════════════════════════════════════════════════════════

describe('finishing onboarding', function () {
    it('completes onboarding when the suggestion is confirmed, at hub precision', function () {
        $berlin = onboardingBerlin();
        CityCell::query()->create(['geohash' => 'u33d9', 'city_id' => $berlin->id]);
        $member = onboardingMember();
        $client = onboardingEnableAnalytics();
        onboardingRefuseEveryRequest();

        // The picker's half: the cell is already resolved, so the suggestion costs no lookup.
        Livewire::actingAs($member)->test(AreaPicker::class, ['mode' => 'onboarding'])
            ->dispatch('guest-cell-updated', cell: 'u33d9', source: 'browser')
            ->call('confirm')
            ->assertDispatched('area-set', precision: 'hub', source: 'declared', hintSource: 'device_cell');

        // The page's half. The payload claims a device-located neighborhood: what is reported is what the row holds.
        Livewire::actingAs($member)->test(SetHomeArea::class)
            ->dispatch('area-set', precision: 'neighborhood', source: 'browser', hintSource: 'device_cell')
            ->assertRedirect(route('dashboard'));

        $fresh = $member->fresh();
        expect($fresh->profile_complete)->toBeTrue()
            ->and($fresh->profile_version)->toBe(1)
            ->and($fresh->profile_updated_at)->not->toBeNull()
            ->and($fresh->homeArea()?->precision)->toBe(HomeAreaPrecision::Hub)
            ->and(onboardingEvents($client))->toBe(['onboarding.area_shown', 'onboarding.area_confirmed', 'onboarding.completed'])
            ->and(onboardingProperties($client)[1])->toBe(['precision' => 'hub', 'source' => 'declared'])
            ->and(onboardingProperties($client)[2])->toBe(['area_set' => true]);

        // The completion log line names the member, the hub and the precision — and no coordinate.
        expect($this->logRecord('Onboarding completed')['context'])->toBe([
            'user_id' => $member->id,
            'area_set' => true,
            'city_id' => $berlin->id,
            'precision' => 'hub',
            'profile_version' => 1,
        ]);
    });

    it('captures onboarding.area_refined when the area is a neighborhood', function () {
        $berlin = onboardingBerlin();
        $member = onboardingMember();
        $client = onboardingEnableAnalytics();
        onboardingFakeNominatim(
            city: [
                'osm_type' => 'relation', 'osm_id' => 62422, 'lat' => '52.5173885', 'lon' => '13.3951309',
                'name' => 'Berlin', 'display_name' => 'Berlin, Deutschland',
                'address' => ['city' => 'Berlin', 'country_code' => 'de'],
                'addresstype' => 'city', 'category' => 'boundary', 'type' => 'administrative',
                'extratags' => ['wikidata' => 'Q64'],
            ],
            district: [
                'osm_type' => 'relation', 'osm_id' => 55764, 'lat' => '52.493', 'lon' => '13.425',
                'name' => 'Mitte', 'display_name' => 'Mitte, Berlin',
                'addresstype' => 'borough', 'category' => 'boundary', 'type' => 'administrative',
            ],
        );

        // The picker's half: Berlin from the list, refined by a device cell.
        Livewire::actingAs($member)->test(AreaPicker::class, ['mode' => 'onboarding'])
            ->call('chooseHub', $berlin->id)
            ->dispatch('guest-cell-updated', cell: 'u33d9', source: 'browser')
            ->call('confirm')
            ->assertDispatched('area-set', precision: 'neighborhood', source: 'browser', hintSource: null);

        Livewire::actingAs($member)->test(SetHomeArea::class)
            ->dispatch('area-set', precision: 'neighborhood', source: 'browser', hintSource: null)
            ->assertRedirect(route('dashboard'));

        expect($member->fresh()->homeArea()?->districtName())->toBe('Mitte')
            ->and(onboardingEvents($client))->toBe([
                'onboarding.area_shown',
                'onboarding.area_confirmed',
                'onboarding.area_refined',
                'onboarding.completed',
            ])
            ->and(onboardingProperties($client)[1])->toBe(['precision' => 'neighborhood', 'source' => 'browser'])
            ->and(onboardingProperties($client)[2])->toBe(['source' => 'browser'])
            ->and(onboardingProperties($client)[3])->toBe(['area_set' => true]);
    });

    it('lets a member who already holds an area finish with it on Skip', function () {
        $berlin = onboardingBerlin();
        $client = onboardingEnableAnalytics();
        // An area the cut-over carried over, before this screen was ever shown.
        $member = User::factory()->withHomeArea($berlin)->create(['profile_complete' => false]);
        $member->update(['home_source' => HomeAreaService::SOURCE_IMPORT]);
        onboardingRefuseEveryRequest();

        // The screen shows the area; the member moves on.
        Livewire::actingAs($member)->test(AreaPicker::class, ['mode' => 'onboarding'])
            ->assertSeeHtml('data-area-state="confirmed"')
            ->assertSee(__('location.content_area_hub', ['city' => 'Berlin'], 'en'))
            ->call('skip')
            ->assertDispatched('area-skipped', hintSource: null);

        Livewire::actingAs($member)->test(SetHomeArea::class)
            ->dispatch('area-skipped', hintSource: null)
            ->assertRedirect(route('dashboard'));

        expect($member->fresh()->homeArea()?->cityName())->toBe('Berlin')
            ->and(onboardingEvents($client))->toBe(['onboarding.area_shown', 'onboarding.area_confirmed', 'onboarding.completed'])
            ->and(onboardingProperties($client)[1])->toBe(['precision' => 'hub', 'source' => 'import'])
            ->and(onboardingProperties($client)[2])->toBe(['area_set' => true]);
    });

    it('stores the preferred language and the default privacy settings', function () {
        $member = onboardingMember();
        onboardingRefuseEveryRequest();

        Livewire::actingAs($member)->test(SetHomeArea::class)
            ->dispatch('area-skipped', hintSource: null)
            ->assertRedirect('/en/dashboard');

        $fresh = $member->fresh();
        expect($fresh->preferred_language)->toBe(ContentLanguage::En)
            ->and($fresh->privacy_settings)->toBe([
                'location' => 'everyone',
                'game_systems' => 'friends',
                'vibes' => 'friends',
                'campaigns' => 'friends',
                'teams' => 'friends',
                'friends_list' => 'friends',
                'stats' => 'friends',
            ]);
    });
});

// ═══════════════════════════════════════════════════════════
// PAGE ACCESS AND THE GATE
// ═══════════════════════════════════════════════════════════

it('allows unprofiled user to access onboarding page', function () {
    $response = $this->actingAs(onboardingMember())->get(route('onboarding.index'));

    $response->assertOk();
});

it('redirects profiled user away from onboarding to dashboard', function () {
    $user = User::factory()->create(['profile_complete' => true]);

    $response = $this->actingAs($user)->get(route('onboarding.index'));

    $response->assertRedirect(route('dashboard'));
});

it('redirects profiled user on mount', function () {
    $user = User::factory()->create(['profile_complete' => true]);

    Livewire::actingAs($user)
        ->test(SetHomeArea::class)
        ->assertRedirect(route('dashboard'));
});

it('gates every other page behind the area screen until onboarding is finished', function () {
    $member = onboardingMember();

    $this->actingAs($member)->get(route('dashboard'))->assertRedirect(route('onboarding.index'));
});

it('allows profile show route for incomplete user', function () {
    $user = User::factory()->create([
        'profile_complete' => false,
        'email_verified_at' => now(),
    ]);

    $response = $this->actingAs($user)->get(route('profile.show'));

    $response->assertOk();
});

it('allows logout route for incomplete user', function () {
    $user = User::factory()->create([
        'profile_complete' => false,
        'email_verified_at' => now(),
    ]);

    $response = $this->actingAs($user)->post(route('logout'));

    $this->assertGuest();
    $response->assertRedirect(route('root'));
});
