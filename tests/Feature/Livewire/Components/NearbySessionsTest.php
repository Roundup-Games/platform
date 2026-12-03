<?php

use App\Livewire\Components\NearbySessions;
use App\Models\Campaign;
use App\Models\City;
use App\Models\Game;
use App\Models\GameSystem;
use App\Models\Location;
use App\Models\User;
use App\Services\GeocodingService;
use App\Services\Geohash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

// ── Berlin Alexanderplatz — reference point
beforeEach(function () {
    $this->centerLat = 52.5219;
    $this->centerLng = 13.4117;

    // ProximityQuery's ambient slow-query log (info) fires whenever the
    // wall-clock bar is crossed — under the parallel suite it regularly
    // is (seen at 175ms vs the 100ms default), and the strict Log mocks
    // below then die with NoMatchingExpectationException on a log line
    // that is pure timing noise to these tests. Raise the bar out of
    // ambient range — the knob ProximityQuery documents for exactly
    // this (services.proximity.slow_ms).
    config(['services.proximity.slow_ms' => 60000]);
});

/**
 * The cell a browser sends for a position (D360): a fix is reduced to a
 * geohash-5 cell before it leaves the browser, so this is how a test stands
 * the visitor at a point.
 */
function nearby_cell(float $lat, float $lng): string
{
    return Geohash::tilePrefix($lat, $lng, 5);
}

// ═══════════════════════════════════════════════════════════
// RENDERING
// ═══════════════════════════════════════════════════════════

describe('Rendering', function () {
    it('shows session cards when location is set and sessions exist', function () {
        $location = Location::factory()->create([
            'latitude' => 52.5230,
            'longitude' => 13.4120,
        ]);
        $gameSystem = GameSystem::factory()->create([
            'name' => ['en' => 'Dungeons & Dragons 5e'],
            'bgg_rank' => 42,
        ]);
        Game::factory()->create([
            'location_id' => $location->id,
            'game_system_id' => $gameSystem->id,
            'status' => 'scheduled',
            'visibility' => 'public',
            'name' => ['en' => 'Friday Night D&D'],
            'max_players' => 5,
        ]);

        $component = Livewire::test(NearbySessions::class)
            ->call('onGuestLocationUpdated', nearby_cell($this->centerLat, $this->centerLng), 'browser');

        // Just verify the component renders and has sessions
        $sessions = $component->instance()->getSessions();
        expect($sessions)->toHaveCount(1);
        expect($sessions->first()->entity->name)->toBe('Friday Night D&D');
        expect($sessions->first()->game_system->name)->toBe('Dungeons & Dragons 5e');
    });

    it('shows empty state when no sessions nearby', function () {
        // Set location in the middle of nowhere
        Livewire::test(NearbySessions::class)
            ->call('onGuestLocationUpdated', nearby_cell(0.0, 0.0), 'browser')
            ->assertSeeHtml(__('campaigns.content_no_sessions_near_you_yet', [], 'en'));
    });

});

// ═══════════════════════════════════════════════════════════
// LOCATION GATE
// ═══════════════════════════════════════════════════════════

describe('Rendering', function () {
    it('returns sessions sorted by BGG rank then distance', function () {
        $location = Location::factory()->create([
            'latitude' => 52.5230,
            'longitude' => 13.4120,
        ]);

        // High-ranked game system (rank 5)
        $topSystem = GameSystem::factory()->create(['name' => ['en' => 'Top Game'], 'bgg_rank' => 5]);
        // Lower-ranked game system (rank 500)
        $lowerSystem = GameSystem::factory()->create(['name' => ['en' => 'Lower Game'], 'bgg_rank' => 500]);
        // No rank
        $noRankSystem = GameSystem::factory()->create(['name' => ['en' => 'No Rank Game'], 'bgg_rank' => null]);

        Game::factory()->create([
            'location_id' => $location->id,
            'game_system_id' => $lowerSystem->id,
            'status' => 'scheduled',
            'visibility' => 'public',
            'name' => ['en' => 'Lower Ranked Session'],
        ]);
        Game::factory()->create([
            'location_id' => $location->id,
            'game_system_id' => $topSystem->id,
            'status' => 'scheduled',
            'visibility' => 'public',
            'name' => ['en' => 'Top Ranked Session'],
        ]);
        Game::factory()->create([
            'location_id' => $location->id,
            'game_system_id' => $noRankSystem->id,
            'status' => 'scheduled',
            'visibility' => 'public',
            'name' => ['en' => 'No Rank Session'],
        ]);

        $component = Livewire::test(NearbySessions::class)
            ->call('onGuestLocationUpdated', nearby_cell($this->centerLat, $this->centerLng), 'browser');

        $sessions = $component->instance()->getSessions();
        $names = $sessions->map(fn ($s) => $s->entity->name)->toArray();

        // Top ranked first, then lower ranked, then no rank (nulls last)
        expect($names[0])->toBe('Top Ranked Session');
        expect($names[1])->toBe('Lower Ranked Session');
        expect($names[2])->toBe('No Rank Session');
    });

    it('excludes non-public sessions', function () {
        $location = Location::factory()->create([
            'latitude' => 52.5230,
            'longitude' => 13.4120,
        ]);

        Game::factory()->create([
            'location_id' => $location->id,
            'status' => 'scheduled',
            'visibility' => 'private',
            'name' => ['en' => 'Private Session'],
        ]);
        Game::factory()->create([
            'location_id' => $location->id,
            'status' => 'scheduled',
            'visibility' => 'public',
            'name' => ['en' => 'Public Session'],
        ]);

        $component = Livewire::test(NearbySessions::class)
            ->call('onGuestLocationUpdated', nearby_cell($this->centerLat, $this->centerLng), 'browser');

        $sessions = $component->instance()->getSessions();
        expect($sessions)->toHaveCount(1);
        expect($sessions->first()->entity->name)->toBe('Public Session');
    });

    it('excludes non-scheduled sessions', function () {
        $location = Location::factory()->create([
            'latitude' => 52.5230,
            'longitude' => 13.4120,
        ]);

        Game::factory()->create([
            'location_id' => $location->id,
            'status' => 'completed',
            'visibility' => 'public',
        ]);

        $component = Livewire::test(NearbySessions::class)
            ->call('onGuestLocationUpdated', nearby_cell($this->centerLat, $this->centerLng), 'browser');

        $sessions = $component->instance()->getSessions();
        expect($sessions)->toHaveCount(0);
    });

    it('respects the limit parameter', function () {
        $location = Location::factory()->create([
            'latitude' => 52.5230,
            'longitude' => 13.4120,
        ]);

        Game::factory()->count(5)->create([
            'location_id' => $location->id,
            'status' => 'scheduled',
            'visibility' => 'public',
        ]);

        $component = Livewire::test(NearbySessions::class, ['limit' => 2])
            ->call('onGuestLocationUpdated', nearby_cell($this->centerLat, $this->centerLng), 'browser');

        $sessions = $component->instance()->getSessions();
        expect($sessions)->toHaveCount(2);
    });
});

// ═══════════════════════════════════════════════════════════
// CAMPAIGN INCLUSION
// ═══════════════════════════════════════════════════════════

describe('Campaign inclusion', function () {
    it('includes campaigns with nearby sessions', function () {
        $location = Location::factory()->create([
            'latitude' => 52.5230,
            'longitude' => 13.4120,
        ]);
        $gameSystem = GameSystem::factory()->create(['name' => ['en' => 'D&D 5e'], 'bgg_rank' => 1]);
        $campaign = Campaign::factory()->create([
            'game_system_id' => $gameSystem->id,
            'visibility' => 'public',
            'status' => 'active',
            'name' => ['en' => 'Weekly D&D Campaign'],
        ]);

        // Campaign session at nearby location
        Game::factory()->create([
            'location_id' => $location->id,
            'campaign_id' => $campaign->id,
            'game_system_id' => $gameSystem->id,
            'status' => 'scheduled',
            'visibility' => 'public',
        ]);

        $component = Livewire::test(NearbySessions::class)
            ->call('onGuestLocationUpdated', nearby_cell($this->centerLat, $this->centerLng), 'browser');

        $sessions = $component->instance()->getSessions();
        $campaignResults = $sessions->filter(fn ($s) => $s->type === 'campaign');
        expect($campaignResults)->toHaveCount(1);
        expect($campaignResults->first()->entity->name)->toBe('Weekly D&D Campaign');
    });

    it('excludes campaigns when includeCampaigns is false', function () {
        $location = Location::factory()->create([
            'latitude' => 52.5230,
            'longitude' => 13.4120,
        ]);
        $campaign = Campaign::factory()->create([
            'visibility' => 'public',
            'status' => 'active',
        ]);

        Game::factory()->create([
            'location_id' => $location->id,
            'campaign_id' => $campaign->id,
            'status' => 'scheduled',
            'visibility' => 'public',
        ]);

        $component = Livewire::test(NearbySessions::class, ['includeCampaigns' => false])
            ->call('onGuestLocationUpdated', nearby_cell($this->centerLat, $this->centerLng), 'browser');

        $sessions = $component->instance()->getSessions();
        $campaignResults = $sessions->filter(fn ($s) => $s->type === 'campaign');
        expect($campaignResults)->toHaveCount(0);
    });
});

// ═══════════════════════════════════════════════════════════
// DISTANCE BADGE & FORMATTING
// ═══════════════════════════════════════════════════════════

describe('Distance formatting', function () {
    it('renders distance badge in session card', function () {
        $location = Location::factory()->create([
            'latitude' => 52.5230,
            'longitude' => 13.4120,
        ]);
        Game::factory()->create([
            'location_id' => $location->id,
            'status' => 'scheduled',
            'visibility' => 'public',
            'name' => ['en' => 'Nearby Game'],
        ]);

        $component = Livewire::test(NearbySessions::class)
            ->call('onGuestLocationUpdated', nearby_cell($this->centerLat, $this->centerLng), 'browser');

        $sessions = $component->instance()->getSessions();
        expect($sessions)->toHaveCount(1);
        // The distance is measured from the visitor's cell centre (D360: a fix
        // is reduced to a cell about 4.9 × 3.0 km before it is sent), so a game
        // around the corner reads as up to one cell away — never as metres.
        expect($sessions->first()->distance_km)->toBeGreaterThan(0);
        expect($sessions->first()->distance_km)->toBeLessThan(5);
    });
});

// ═══════════════════════════════════════════════════════════
// BGG RANK BADGE
// ═══════════════════════════════════════════════════════════

describe('BGG rank badge', function () {
    it('shows BGG top-100 badge for ranked systems', function () {
        $location = Location::factory()->create([
            'latitude' => 52.5230,
            'longitude' => 13.4120,
        ]);
        $gameSystem = GameSystem::factory()->create([
            'name' => ['en' => 'Gloomhaven'],
            'bgg_rank' => 1,
        ]);
        Game::factory()->create([
            'location_id' => $location->id,
            'game_system_id' => $gameSystem->id,
            'status' => 'scheduled',
            'visibility' => 'public',
        ]);

        Livewire::test(NearbySessions::class)
            ->call('onGuestLocationUpdated', nearby_cell($this->centerLat, $this->centerLng), 'browser')
            ->assertSeeHtml('#1');
    });
});

// ═══════════════════════════════════════════════════════════
// FALLBACK RADIUS
// ═══════════════════════════════════════════════════════════

describe('Fallback radius', function () {
    it('falls back to wider radius when primary returns nothing', function () {
        // Location 15km away — outside default 10km, inside 50km fallback
        $farLocation = Location::factory()->create([
            'latitude' => 52.63,
            'longitude' => 13.55,
        ]);
        Game::factory()->create([
            'location_id' => $farLocation->id,
            'status' => 'scheduled',
            'visibility' => 'public',
            'name' => ['en' => 'Distant Session'],
        ]);

        $component = Livewire::test(NearbySessions::class)
            ->call('onGuestLocationUpdated', nearby_cell($this->centerLat, $this->centerLng), 'browser');

        // Check that fallback was triggered
        expect($component->get('triedFallback'))->toBeTrue('Fallback should have been tried');
        expect($component->get('usingFallbackRadius'))->toBeTrue('Should be using fallback radius');

        $sessions = $component->instance()->getSessions();
        expect($sessions)->toHaveCount(1);
        expect($sessions->first()->entity->name)->toBe('Distant Session');
    });
});

// ═══════════════════════════════════════════════════════════
// ═══════════════════════════════════════════════════════════
// OBSERVABILITY
// ═══════════════════════════════════════════════════════════

describe('Observability', function () {
    it('logs location gate conversion event', function () {
        $location = Location::factory()->create([
            'latitude' => 52.5230,
            'longitude' => 13.4120,
        ]);
        Game::factory()->create([
            'location_id' => $location->id,
            'status' => 'scheduled',
            'visibility' => 'public',
        ]);

        Log::shouldReceive('info')
            ->once()
            // Null-safe context access: the matcher runs against EVERY info() call
            // while looking for the match — unrelated component noise (Discord
            // observer etc.) without a 'source' key crashed it under load.
            ->withArgs(fn (string $message, array $context) => ($context['source'] ?? null) === 'browser' &&
                $context['result_count'] === 1
            );

        $component = Livewire::test(NearbySessions::class)
            ->call('onGuestLocationUpdated', nearby_cell($this->centerLat, $this->centerLng), 'browser');

        // Behavioral backstop: the guest cell was actually applied.
        expect($component->get('guestCell'))->toBe(nearby_cell($this->centerLat, $this->centerLng));
    });
});

// ═══════════════════════════════════════════════════════════
// GUEST COORDINATE RATE-LIMITING (T07 / MEDIUM-4 DEFENCE-IN-DEPTH)
// ═══════════════════════════════════════════════════════════

describe('Guest coordinate rate-limiting (T07 defence-in-depth)', function () {
    it('allows up to 10 guest coordinate updates per minute then silently retains the last accepted coordinates', function () {
        $component = Livewire::test(NearbySessions::class);

        // 10 rapid updates from one session are accepted (per-session/IP cap = 10/min).
        // 0.05° apart, so every update is another cell and each is visible.
        $cells = array_map(fn (int $i): string => nearby_cell(52.50 + ($i * 0.05), 13.40 + ($i * 0.05)), range(1, 10));
        expect(array_unique($cells))->toHaveCount(10);

        foreach ($cells as $i => $cell) {
            $component->call('onGuestLocationUpdated', $cell, 'browser');
            expect($component->get('guestCell'))->toBe($cell, 'update #'.($i + 1).' should be accepted');
        }

        // The 11th update is silently throttled — the cell stays at the last
        // accepted value (no visible error; an attacker gets no feedback).
        $component->call('onGuestLocationUpdated', nearby_cell(89.999, -179.999), 'browser');

        expect($component->get('guestCell'))->toBe($cells[9])
            ->and($component->get('guestLocationSource'))->toBe('browser');
    });

    it('does not re-query sessions or emit a conversion log when throttled', function () {
        // The throttled handler returns before getSessions()/conversion logging,
        // so only the 10 accepted updates emit 'Location gate converted'.
        $conversionCount = 0;
        $rateLimitCount = 0;
        Log::shouldReceive('info')
            ->andReturnUsing(function (string $message) use (&$conversionCount, &$rateLimitCount) {
                if ($message === 'Location gate converted') {
                    $conversionCount++;
                }
                if ($message === 'guest_location.rate_limited') {
                    $rateLimitCount++;
                }
            });

        $component = Livewire::test(NearbySessions::class);
        for ($i = 1; $i <= 15; $i++) {
            $component->call('onGuestLocationUpdated', nearby_cell(52.50 + ($i * 0.05), 13.40 + ($i * 0.05)), 'browser');
        }

        expect($conversionCount)->toBe(10, 'Only the 10 accepted updates emit a conversion log')
            ->and($rateLimitCount)->toBe(5, 'Updates 11-15 (5 calls) each log the rate-limit hit');
    });

    it('logs rate-limit hits at info level with an IP hash and never the raw IP', function () {
        $rateLimitContexts = [];
        Log::shouldReceive('info')
            ->andReturnUsing(function (string $message, array $context = []) use (&$rateLimitContexts) {
                if ($message === 'guest_location.rate_limited') {
                    $rateLimitContexts[] = $context;
                }
            });

        $component = Livewire::test(NearbySessions::class);
        for ($i = 1; $i <= 11; $i++) {
            $component->call('onGuestLocationUpdated', nearby_cell(52.50 + ($i * 0.05), 13.40 + ($i * 0.05)), 'browser');
        }

        expect($rateLimitContexts)->toHaveCount(1, 'the 11th update triggers exactly one rate-limit log');

        $ctx = $rateLimitContexts[0];
        expect($ctx)->toHaveKey('ip_hash')
            ->and(strlen($ctx['ip_hash']))->toBe(64, 'ip_hash is a sha256 hex (64 chars)')
            ->and($ctx)->not->toHaveKey('ip')
            ->and($ctx)->not->toHaveKey('ip_address');
        // The raw IP must never appear as a context value either
        $rawIp = request()->ip();
        if ($rawIp !== null) {
            expect($ctx['ip_hash'])->not->toBe($rawIp);
        }
    });
});

// ═══════════════════════════════════════════════════════════
// WHERE THE VISITOR STANDS: A MEMBER'S HOME AREA, OR A TYPED CITY
describe('A member with a home area', function () {
    it('sees nearby sessions from their area, never the location gate', function () {
        $location = Location::factory()->create(['latitude' => 52.5230, 'longitude' => 13.4120]);
        Game::factory()->create([
            'location_id' => $location->id,
            'status' => 'scheduled',
            'visibility' => 'public',
            'name' => ['en' => 'Friday Night D&D'],
            'date_time' => now()->addDays(3),
        ]);
        $berlin = City::factory()->canonical(['city' => 'Berlin', 'slug' => 'berlin', 'latitude' => 52.5219, 'longitude' => 13.4117])->create();
        actingAs(User::factory()->withHomeArea($berlin)->create());

        $component = Livewire::test(NearbySessions::class);

        expect($component->instance()->getSessions())->toHaveCount(1)
            ->and($component->instance()->searchOrigin()['source'])->toBe('home');

        // The gate's copy is not on the page: there is somewhere to stand.
        $component->assertDontSee(__('campaigns.content_show_me_sessions_near_me'))
            ->assertSee('Friday Night D&D');
    });

    it('loads the game systems of every nearby campaign in one query', function () {
        // A member with an area never saw the gate, so the campaign leg of the
        // widget had never run for them — and it read each campaign's system
        // lazily (a strict-mode 500 on a dev box, an N+1 in production). The
        // suite allows lazy loading, so the query count is what is pinned.
        $location = Location::factory()->create(['latitude' => 52.5230, 'longitude' => 13.4120]);
        foreach (['Weekly D&D Campaign', 'Bi-weekly Pathfinder'] as $name) {
            // The factory attaches a game system of its own; the component
            // re-reads the rows, so what it loads is what is pinned here.
            $campaign = Campaign::factory()->create([
                'visibility' => 'public',
                'status' => 'active',
                'name' => ['en' => $name],
            ]);
            Game::factory()->create([
                'location_id' => $location->id,
                'campaign_id' => $campaign->id,
                'status' => 'scheduled',
                'visibility' => 'public',
                'date_time' => now()->addDays(5),
            ]);
        }
        $berlin = City::factory()->canonical(['city' => 'Berlin', 'slug' => 'berlin', 'latitude' => 52.5219, 'longitude' => 13.4117])->create();
        actingAs(User::factory()->withHomeArea($berlin)->create());

        $component = Livewire::test(NearbySessions::class);

        $component->assertOk()->assertSee('Weekly D&D Campaign')->assertSee('Bi-weekly Pathfinder');

        $items = $component->instance()->getSessions()->filter(fn ($s) => $s->type === 'campaign');
        expect($items)->toHaveCount(2)
            ->and($items->every(fn ($s) => $s->entity->relationLoaded('gameSystems')))->toBeTrue();

        // Reading both cards' systems costs one query, not one per campaign.
        DB::flushQueryLog();
        DB::enableQueryLog();
        $items->each(fn ($s) => $s->entity->gameSystems->first()?->name);
        $systemQueries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'game_systems'));
        DB::disableQueryLog();

        expect($systemQueries)->toHaveCount(0);
    });

    it('still gets the gate when they have no area and no browse cell', function () {
        actingAs(User::factory()->create());

        Livewire::test(NearbySessions::class)
            ->assertSee(__('campaigns.content_show_me_sessions_near_me'));
    });
});

describe('A typed city', function () {
    it('is resolved through the registry first, without the geocoder, and kept as a cell', function () {
        $geocoder = Mockery::mock(GeocodingService::class);
        $geocoder->shouldReceive('searchCities')->never();
        app()->instance(GeocodingService::class, $geocoder);
        City::factory()->canonical(['city' => 'Berlin', 'slug' => 'berlin', 'latitude' => 52.5219, 'longitude' => 13.4117])->create();

        $component = Livewire::test(NearbySessions::class)
            ->set('cityQuery', 'Berlin')
            ->call('searchCity');

        expect($component->get('guestCell'))->toBe(nearby_cell(52.5219, 13.4117))
            ->and($component->get('guestLocationSource'))->toBe('manual')
            ->and($component->get('guestLocationLabel'))->toBe('Berlin (DEU)')
            ->and($component->instance()->searchOrigin()['source'])->toBe('manual');
    });

    it('falls back to the geocoder for a city the registry does not know', function () {
        $geocoder = Mockery::mock(GeocodingService::class);
        $geocoder->shouldReceive('searchCities')->once()->with('Nowhere-on-Sea')->andReturn([[
            'osm_type' => 'R', 'osm_id' => 1, 'osm_class' => 'boundary', 'wikidata_id' => null,
            'name' => 'Nowhere-on-Sea', 'country_code' => 'GBR', 'latitude' => 52.5219, 'longitude' => 13.4117,
        ]]);
        app()->instance(GeocodingService::class, $geocoder);

        $component = Livewire::test(NearbySessions::class)
            ->set('cityQuery', 'Nowhere-on-Sea')
            ->call('searchCity');

        expect($component->get('guestCell'))->toBe(nearby_cell(52.5219, 13.4117))
            ->and($component->get('guestLocationLabel'))->toBe('Nowhere-on-Sea (GBR)');
    });

    it('is refused with one message when neither knows it, and nothing is adopted', function () {
        $geocoder = Mockery::mock(GeocodingService::class);
        $geocoder->shouldReceive('searchCities')->once()->andReturn([]);
        app()->instance(GeocodingService::class, $geocoder);

        Livewire::test(NearbySessions::class)
            ->set('cityQuery', 'Nowhereville')
            ->call('searchCity')
            ->assertHasErrors(['cityQuery'])
            ->assertSee(__('location.error_city_not_found'))
            ->assertSet('guestCell', null);
    });
});
