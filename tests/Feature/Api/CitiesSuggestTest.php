<?php

use App\Models\Location;
use Illuminate\Support\Facades\Http;
use Tests\Traits\CapturesLogRecords;

use function Pest\Laravel\getJson;

/*
 * GET /api/v1/cities/suggest (D174, D390): the registry's own name search
 * behind a JSON answer — alias rules, the normalised slug, then trigram
 * similarity against the registry name and every language's display name.
 * Registry-only: it never calls the geocoder (D360, D366), and a hub is
 * named in the request's language.
 *
 * The endpoint carries no locale middleware: on its own it answers in the
 * application's default language; the venue proposal form calls the
 * controller in-request, where the member's locale is already set — the two
 * cases below.
 */
uses(CapturesLogRecords::class);

beforeEach(function () {
    serializeCityRegistryWrites();
    Http::fake(fn () => throw new RuntimeException('The suggest endpoint must never call the geocoder.'));
});

it('suggests a hub under the name of the reader\'s language, for a typed translation too', function () {
    // The production shape: a row keyed on "Munich", with what OpenStreetMap calls it (D390).
    createHubCity('Munich', 48.1375, 11.575, [
        'slug' => 'munich',
        'display_name' => ['en' => 'Munich', 'de' => 'München'],
    ]);
    createHubCity('Berlin', 52.5173885, 13.3951309);

    // A German member typing four letters of the German name.
    app()->setLocale('de');
    $german = getJson(route('api.cities.suggest', ['q' => 'Münc']))->assertOk()->json('suggestions');

    expect($german)->toHaveCount(1)
        ->and($german[0]['city'])->toBe('München')
        ->and($german[0]['slug'])->toBe('munich')
        ->and($german[0]['hub_url'])->toBe('/cities/munich');

    app()->setLocale('en');
    $english = getJson(route('api.cities.suggest', ['q' => 'Munich']))->assertOk()->json('suggestions');

    expect($english[0]['city'])->toBe('Munich');

    Http::assertNothingSent();
});

it('keeps the shape of a suggestion, with the hub\'s place count and curation state', function () {
    $munich = createHubCity('Munich', 48.1375, 11.575, ['slug' => 'munich', 'curation_state' => 'curated']);
    Location::factory()->count(2)->inCity($munich)->create();

    $suggestion = getJson(route('api.cities.suggest', ['q' => 'Munich']))->assertOk()->json('suggestions.0');

    expect($suggestion)->toBe([
        'city' => 'Munich',
        'slug' => 'munich',
        'hub_url' => '/cities/munich',
        'locations' => 2,
        'curated' => true,
    ]);
});

it('never suggests a hidden hub, under any tier', function () {
    createHubCity('Munich', 48.1375, 11.575, [
        'slug' => 'munich',
        'hidden' => true,
        'display_name' => ['de' => 'München'],
    ]);

    getJson(route('api.cities.suggest', ['q' => 'munich']))->assertOk()->assertJson(['suggestions' => []]);
    getJson(route('api.cities.suggest', ['q' => 'München']))->assertOk()->assertJson(['suggestions' => []]);
});

it('answers nothing for a query under three characters', function () {
    createHubCity('Munich', 48.1375, 11.575, ['slug' => 'munich']);

    getJson(route('api.cities.suggest', ['q' => 'Mu']))->assertOk()->assertJson(['suggestions' => []]);
});
