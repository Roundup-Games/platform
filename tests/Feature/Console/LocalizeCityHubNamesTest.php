<?php

use App\Models\City;
use App\Models\CityAlias;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Traits\CapturesLogRecords;

uses(CapturesLogRecords::class);

/*
 * cityhubs:localize-names (D390): the catch-up for hubs that took their
 * OpenStreetMap identity before names per language were part of a lookup.
 * One /lookup request names many hubs; the registry writes the languages a
 * hub lacks and teaches the alias book the names. A hub with a name is never
 * looked up again.
 *
 * Hub-fixture serialization: see serializeCityRegistryWrites() in tests/Pest.php.
 * One Http::fake callback per test: callbacks stack (KNOWLEDGE L417).
 */
beforeEach(function () {
    serializeCityRegistryWrites();
    Cache::flush();
    $this->captureLogRecords();
});

/**
 * One city-level object as a /lookup answer carries it: identity, address
 * and what OpenStreetMap calls the city in each language.
 *
 * @param  array<string, string>  $namedetails
 */
function localizeNamesCityResult(string $name, int $osmId, string $countryCode, array $namedetails): array
{
    return [
        'osm_type' => 'relation',
        'osm_id' => $osmId,
        'lat' => '48.1351',
        'lon' => '11.5820',
        'name' => $name,
        'display_name' => $name.', Land',
        'address' => ['city' => $name, 'country_code' => $countryCode],
        'addresstype' => 'city',
        'category' => 'boundary',
        'type' => 'administrative',
        'extratags' => ['wikidata' => 'Q1726'],
        'namedetails' => $namedetails,
    ];
}

/**
 * Answer the one /lookup with these bodies, and nothing else.
 */
function localizeNamesFakeLookup(array $bodies): void
{
    Http::fake(function (HttpRequest $request) use ($bodies) {
        if (str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/lookup')) {
            return Http::response($bodies, 200);
        }

        throw new RuntimeException('Unexpected request while naming hubs: '.$request->method().' '.$request->uri());
    });
}

/**
 * The two production rows that were identified before names existed.
 *
 * @return array{munich: City, vienna: City}
 */
function localizeNamesSeedHubs(): array
{
    return [
        'munich' => createHubCity('Munich', 48.1351, 11.5820, ['slug' => 'munich', 'osm_type' => 'R', 'osm_id' => 62428, 'wikidata_id' => 'Q1726']),
        'vienna' => createHubCity('Vienna', 48.2084, 16.3731, ['slug' => 'vienna', 'osm_type' => 'R', 'osm_id' => 109166, 'wikidata_id' => 'Q1741']),
    ];
}

it('gives every unnamed hub its names and teaches the alias book, in one request', function () {
    $hubs = localizeNamesSeedHubs();
    // A hub that already carries a name is not looked up.
    createHubCity('Berlin', 52.5173885, 13.3951309, ['slug' => 'berlin', 'osm_type' => 'R', 'osm_id' => 62422, 'display_name' => ['en' => 'Berlin']]);
    localizeNamesFakeLookup([
        localizeNamesCityResult('Wien', 109166, 'at', ['name' => 'Wien', 'name:de' => 'Wien', 'name:en' => 'Vienna']),
        localizeNamesCityResult('München', 62428, 'de', ['name' => 'München', 'name:de' => 'München', 'name:en' => 'Munich']),
    ]);

    $this->artisan('cityhubs:localize-names')
        ->expectsOutputToContain('name        munich: Munich (en) · München (de)')
        ->expectsOutputToContain('name        vienna: Vienna (en) · Wien (de)')
        ->assertSuccessful();

    expect($hubs['munich']->fresh()->displayNames())->toEqual(['en' => 'Munich', 'de' => 'München'])
        ->and($hubs['vienna']->fresh()->displayNames())->toEqual(['en' => 'Vienna', 'de' => 'Wien'])
        ->and(CityAlias::query()->whereIn('normalized_key', ['munchen', 'wien'])->count())->toBe(2)
        ->and(CityAlias::query()->where('normalized_key', 'munchen')->value('city_id'))->toBe($hubs['munich']->id);

    // Both identities travelled in one request.
    Http::assertSentCount(1);
    Http::assertSent(function (HttpRequest $request): bool {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        // Alphabetical by slug, the order the command reads hubs in.
        return $query === ['osm_ids' => 'R62428,R109166', 'format' => 'jsonv2', 'addressdetails' => '1', 'extratags' => '1', 'namedetails' => '1'];
    });
});

it('logs cityhub.names_filled with the counts of the run', function () {
    localizeNamesSeedHubs();
    localizeNamesFakeLookup([
        localizeNamesCityResult('München', 62428, 'de', ['name' => 'München', 'name:de' => 'München', 'name:en' => 'Munich']),
        localizeNamesCityResult('Wien', 109166, 'at', ['name' => 'Wien', 'name:de' => 'Wien', 'name:en' => 'Vienna']),
    ]);

    $this->artisan('cityhubs:localize-names')->assertSuccessful();

    $records = array_values(array_filter($this->logRecords(), fn (array $record): bool => $record['message'] === 'cityhub.names_filled'));

    expect($records)->toHaveCount(1)
        ->and($records[0]['level_name'])->toBe('INFO')
        ->and(Arr::except($records[0]['context'], ['duration_ms']))->toBe([
            'hubs' => 2,
            'named' => 2,
            'languages' => 4,
            'aliases' => 2,
            'unchanged' => 0,
            'unresolved' => 0,
            'dry_run' => false,
        ]);
});

it('asks for nothing on a second run', function () {
    $hubs = localizeNamesSeedHubs();
    localizeNamesFakeLookup([
        localizeNamesCityResult('München', 62428, 'de', ['name' => 'München', 'name:de' => 'München', 'name:en' => 'Munich']),
        localizeNamesCityResult('Wien', 109166, 'at', ['name' => 'Wien', 'name:de' => 'Wien', 'name:en' => 'Vienna']),
    ]);
    $this->artisan('cityhubs:localize-names')->assertSuccessful();

    $this->artisan('cityhubs:localize-names')
        ->expectsOutputToContain('Every identified hub already carries its names.')
        ->assertSuccessful();

    // The first run's request is the only one ever made.
    Http::assertSentCount(1);
    expect(CityAlias::query()->count())->toBe(2)
        ->and($hubs['munich']->fresh()->displayNames())->toEqual(['en' => 'Munich', 'de' => 'München']);
});

it('prints a real plan in a dry run, and writes nothing', function () {
    $hubs = localizeNamesSeedHubs();
    localizeNamesFakeLookup([
        localizeNamesCityResult('München', 62428, 'de', ['name' => 'München', 'name:de' => 'München', 'name:en' => 'Munich']),
        localizeNamesCityResult('Wien', 109166, 'at', ['name' => 'Wien', 'name:de' => 'Wien', 'name:en' => 'Vienna']),
    ]);

    $this->artisan('cityhubs:localize-names', ['--dry-run' => true])
        ->expectsOutputToContain('Dry run: every unnamed hub is looked up, nothing is written.')
        ->expectsOutputToContain('name        munich: Munich (en) · München (de)')
        ->assertSuccessful();

    expect($hubs['munich']->fresh()->displayName('de'))->toBe('Munich')
        ->and($hubs['vienna']->fresh()->displayNames())->toBe([])
        ->and(CityAlias::query()->count())->toBe(0)
        ->and(collect($this->logRecords())->first(fn (array $record): bool => $record['message'] === 'cityhub.names_filled')['context']['dry_run'])->toBeTrue();
});

it('reports a hub OpenStreetMap does not answer for, and leaves it untouched', function () {
    $hubs = localizeNamesSeedHubs();
    localizeNamesFakeLookup([
        // Only Munich is answered.
        localizeNamesCityResult('München', 62428, 'de', ['name' => 'München', 'name:de' => 'München', 'name:en' => 'Munich']),
    ]);

    $this->artisan('cityhubs:localize-names')
        ->expectsOutputToContain('unresolved  vienna: OpenStreetMap did not answer for its identity, left untouched')
        ->expectsOutputToContain('1 unresolved')
        ->assertSuccessful();

    expect($hubs['vienna']->fresh()->displayNames())->toBe([])
        ->and($hubs['munich']->fresh()->displayNames())->toEqual(['en' => 'Munich', 'de' => 'München']);
});

it('runs cleanly when there is nothing to name', function () {
    Http::fake(fn () => throw new RuntimeException('Nothing to look up.'));

    $this->artisan('cityhubs:localize-names')
        ->expectsOutputToContain('Every identified hub already carries its names. Nothing to look up.')
        ->assertSuccessful();

    Http::assertNothingSent();
});
