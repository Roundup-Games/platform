<?php

use App\Console\Dev\DemoSeedCommand;
use App\Enums\HomeAreaPrecision;
use App\Enums\VenueType;
use App\Models\City;
use App\Models\CityAlias;
use App\Models\CityCell;
use App\Models\Location;
use App\Models\User;
use App\Services\CityRegistryService;
use App\Services\Geohash;
use Illuminate\Database\Eloquent\Collection;

/*
|--------------------------------------------------------------------------
| DemoSeedCommand — the demo's places, hubs and home areas
|--------------------------------------------------------------------------
|
| The same seeder contract as DemoSeedCommandTest, pinned where the demo
| had silently fallen behind the platform (2026-12-06 audit):
|
|  - no demo venue had a type, a verification or a hub link, so none was
|    listed on /venues or on a city hub page, and every demo hub answered
|    "not found" (a hub is public only once a place is linked to it);
|  - every member's home area was the bare hub, never a neighborhood;
|  - every player carried the same one-line bio.
|
| These run with --cohort-only: places, hubs and home areas are created on
| that path too, so the fast path proves them without the noise blocks.
*/

beforeEach(function () {
    // The seed writes three hubs with fixed slugs and OSM ids, and their
    // cells: fixed registry keys, so this file takes the city lock
    // (serializeCityRegistryWrites, tests/Pest.php).
    serializeCityRegistryWrites();

    seedDemoGameSystems();
});

/** @return array<string, mixed> */
function demoSeedContentOptions(): array
{
    return [
        '--users' => '40',
        '--gms' => '4',
        '--subscribers' => '1',
        '--cohort-only' => true,
    ];
}

/** @return Collection<int, Location> */
function demoSeedContentVenues()
{
    return Location::withoutGlobalScopes()->where('source', 'demo-seed')->orderBy('name')->get();
}

it('lists the curated demo venues on the public venue pages and on their hub', function () {
    $this->artisan('demo:seed', demoSeedContentOptions())->assertSuccessful();

    $venues = demoSeedContentVenues();
    $hubs = City::query()->whereIn('slug', ['berlin', 'hamburg', 'munchen'])->get()->keyBy('city');

    expect($venues)->toHaveCount(53);

    foreach ($venues as $venue) {
        $hub = $hubs->get($venue->city);

        expect($hub)->not->toBeNull()
            ->and($venue->country)->toBe('DEU')
            ->and($venue->venue_type)->not->toBeNull()
            ->and($venue->city_id)->toBe($hub->id)
            ->and($venue->address)->not->toBeNull()
            ->and($venue->postal_code)->toMatch('/^\d{5}$/')
            // A description worth reading: several words beyond the demo marker.
            ->and(mb_strlen(trim(str_replace(DemoSeedCommand::MARKER, '', (string) $venue->description))))->toBeGreaterThan(40);

        if ($venue->venue_type === VenueType::Other) {
            // A park: a place for games, deliberately without a public page.
            expect($venue->slug)->toBeNull();
        } else {
            expect($venue->is_verified)->toBeTrue()
                ->and($venue->slug)->not->toBeNull();
        }
    }

    // Each name once: the drift sweep flags the same name twice within 200 m.
    expect($venues->pluck('name')->unique())->toHaveCount($venues->count());

    // The public directory and the hub page list what the demo made.
    $response = $this->get('/en/venues');
    $response->assertSuccessful();
    $body = $response->getContent();
    // The directory opens with a dozen places; every one of them a curated venue.
    $listed = $venues->filter(fn (Location $venue): bool => $venue->slug !== null && str_contains($body, e((string) $venue->name)))->count();
    expect($listed)->toBeGreaterThanOrEqual(10);

    $this->get('/en/cities/berlin')->assertSuccessful()->assertSee('Oblomow');
    $this->get('/de/cities/munchen')->assertSuccessful();
});

it('curates the three demo hubs, with their names per language, an alias and their cells', function () {
    $this->artisan('demo:seed', demoSeedContentOptions())->assertSuccessful();

    $berlin = City::query()->where('slug', 'berlin')->firstOrFail();
    $hamburg = City::query()->where('slug', 'hamburg')->firstOrFail();
    $munchen = City::query()->where('slug', 'munchen')->firstOrFail();

    expect($berlin->featured)->toBeTrue()
        ->and($berlin->hidden)->toBeFalse()
        ->and($berlin->curation_state)->toBe('curated')
        ->and(mb_strlen((string) $berlin->getTranslation('intro', 'en')))->toBeGreaterThan(120)
        ->and(mb_strlen((string) $berlin->getTranslation('intro', 'de')))->toBeGreaterThan(120)
        ->and($hamburg->curation_state)->toBe('curated')
        ->and($munchen->curation_state)->toBe('curated')
        ->and($munchen->getTranslation('display_name', 'en'))->toBe('Munich')
        ->and($munchen->getTranslation('display_name', 'de'))->toBe('München');

    // The English name is an alias too, so a typed "Munich" resolves to the hub.
    expect(CityAlias::query()->where('city_id', $munchen->id)->where('normalized_key', 'munich')->exists())->toBeTrue()
        ->and(app(CityRegistryService::class)->searchByName('Munich')->pluck('id'))->toContain($munchen->id);

    // Every demo cell is known to the registry, so nothing in the demo ever
    // needs the geocoder: each venue's cell answers with its hub.
    $registry = app(CityRegistryService::class);
    foreach (demoSeedContentVenues() as $venue) {
        $cell = Geohash::tilePrefix((float) $venue->latitude, (float) $venue->longitude, 5);

        expect($registry->resolveForCell($cell)?->id)->toBe($venue->city_id);
    }
});

it('gives a share of the members a neighborhood as their home area, one district per cell', function () {
    // More members than the other tests seed: the share is a sample proportion,
    // and the band it is held to below needs this many to mean anything.
    $this->artisan('demo:seed', [...demoSeedContentOptions(), '--users' => '500'])->assertSuccessful();

    $members = User::where('email', 'like', '%@example.org')->get();
    $neighbors = $members->filter(fn (User $member): bool => $member->home_precision === HomeAreaPrecision::Neighborhood);
    $districts = [
        'Berlin' => ['Kreuzberg', 'Prenzlauer Berg', 'Friedrichshain', 'Wedding', 'Charlottenburg', 'Schöneberg', 'Steglitz', 'Spandau', 'Pankow'],
        'Hamburg' => ['St. Pauli', 'Eimsbüttel', 'Winterhude', 'Barmbek', 'Wandsbek', 'Harburg', 'Altona', 'Ottensen', 'Niendorf', 'Wilhelmsburg'],
        'München' => ['Schwabing', 'Glockenbach', 'Sendling', 'Neuhausen', 'Bogenhausen', 'Pasing', 'Laim', 'Giesing', 'Milbertshofen', 'Haidhausen'],
    ];

    $share = $neighbors->count() / $members->count();

    // The seeder decides per member with a throw of the dice — about four in
    // ten get a neighborhood — so the share varies from run to run, with a
    // standard deviation of √(p(1−p)/n). The band below lies fifteen points
    // either side of that share. It has to stand well clear of the dice, or the
    // test fails on them rather than on the seeder: at 40 members it was 1.9
    // standard deviations away, and one nightly in fourteen failed that way
    // (2026-12-13, run 49141243858: 10 neighborhoods in 40, exactly a quarter).
    $standardDeviation = sqrt(0.40 * 0.60 / $members->count());
    expect(0.15 / $standardDeviation)->toBeGreaterThanOrEqual(6.0);

    expect($share)->toBeGreaterThan(0.25)->toBeLessThan(0.55);

    foreach ($members as $member) {
        expect($member->home_source)->not->toBeNull()
            ->and($member->home_set_at)->not->toBeNull();

        // Coordinates and tiles agree at either precision.
        expect($member->home_geohash_5)->toBe(Geohash::tilePrefix((float) $member->home_latitude, (float) $member->home_longitude, 5))
            ->and($member->home_geohash_4)->toBe(Geohash::tilePrefix((float) $member->home_latitude, (float) $member->home_longitude, 4));

        if ($member->home_precision !== HomeAreaPrecision::Neighborhood) {
            expect($member->home_district)->toBeNull();

            continue;
        }

        $hub = City::query()->find($member->home_city_id);

        $hub = City::query()->find($member->home_city_id);
        $registry = app(CityRegistryService::class);

        expect($hub)->not->toBeNull()
            ->and($districts[$hub->city] ?? [])->toContain($member->home_district)
            // A neighborhood is the centre of its cell, the way HomeAreaService stores it.
            ->and($member->home_geohash_5)->toBe(Geohash::encode((float) $member->home_latitude, (float) $member->home_longitude, 5))
            ->and($registry->resolveForCell((string) $member->home_geohash_5)?->id)->toBe($member->home_city_id);
    }

    // The platform stores one district per cell: no two names share a cell.
    $byCell = $neighbors->groupBy('home_geohash_5');
    expect($byCell->filter(fn ($group): bool => $group->pluck('home_district')->unique()->count() > 1))->toBeEmpty()
        ->and($neighbors->pluck('home_district')->unique())->toHaveCount($byCell->count());
});

it('gives players specific, varied bios and some venues a manager', function () {
    // More members than the other tests seed: variety here is a count of
    // distinct draws, and the floor below needs this many to stand clear of
    // the dice.
    $this->artisan('demo:seed', [...demoSeedContentOptions(), '--users' => '100'])->assertSuccessful();

    $members = User::where('email', 'like', '%@example.org')->get();
    $bios = $members->map(fn (User $user): string => trim(str_replace(DemoSeedCommand::MARKER, '', (string) $user->bio)))->unique();

    // Each member's bio is drawn from a fixed pool, so the number of distinct
    // bios is a count of distinct draws: about N(1 − (1 − 1/N)^n) of them for
    // a pool of N and n members. The floor has to stand well clear of the
    // dice, or the test fails on them rather than on the seeder: at 40
    // members it was about 3.2 standard deviations away, and a simulation of
    // the pool failed 2.5 runs in a thousand. The pool is private; the count
    // is read by reflection so the margin is computed, never copied. The
    // formula counts every template as shared by every member, which is the
    // lowest the number of distinct bios can be, so the margin it reports is
    // a floor.
    $pool = count((array) (new ReflectionClassConstant(DemoSeedCommand::class, 'PLAYER_BIOS'))->getValue());
    $unseen = (1 - 1 / $pool) ** $members->count();
    $mean = $pool * (1 - $unseen);
    $standardDeviation = sqrt($pool * ($pool - 1) * (1 - 2 / $pool) ** $members->count() + $pool * $unseen - $pool * $pool * $unseen ** 2);
    expect(($mean - 15) / $standardDeviation)->toBeGreaterThanOrEqual(10.0);

    expect($bios->count())->toBeGreaterThan(15)
        ->and($bios->contains(fn (string $bio): bool => $bio === 'Gaming enthusiast based in Berlin.'))->toBeFalse();

    $managers = Location::withoutGlobalScopes()
        ->where('source', 'demo-seed')
        ->whereNotNull('managed_by')
        ->get();

    expect($managers)->not->toBeEmpty();

    foreach ($managers as $venue) {
        $manager = User::query()->find($venue->managed_by);

        expect($manager)->not->toBeNull()
            ->and($manager->email)->toEndWith('@example.org')
            ->and($manager->homeCity?->city)->toBe($venue->city);
    }
});

it('keeps its places, hubs and home areas out of a dry run', function () {
    $venuesBefore = Location::withoutGlobalScopes()->count();
    $cellsBefore = CityCell::query()->count();
    $usersBefore = User::count();

    $this->artisan('demo:seed', ['--users' => '10', '--gms' => '2', '--cohort-only' => true, '--dry-run' => true])->assertSuccessful();

    expect(Location::withoutGlobalScopes()->count())->toBe($venuesBefore)
        ->and(CityCell::query()->count())->toBe($cellsBefore)
        ->and(User::count())->toBe($usersBefore);
});
