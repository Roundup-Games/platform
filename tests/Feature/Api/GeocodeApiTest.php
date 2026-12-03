<?php

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

/**
 * Retirement pin for POST /api/v1/geocode (D377, R121).
 *
 * The endpoint was an anonymous proxy into Nominatim: it forwarded any typed
 * text through GeocodingService::geocode() and answered with precise lat/lng
 * — the coordinates R121 forbids handing to an anonymous caller — and it
 * logged the typed query (the D373 exception). It had no first-party caller.
 * D377 (supersedes D373) retires it outright instead of keeping it behind
 * auth at city level; nothing replaces it. The registry-only typed-city
 * search that already existed, GET /api/v1/cities/suggest, never calls the
 * geocoder.
 *
 * GeocodingService::geocode() itself stays: its two disclosed organizer/admin
 * callers (ProposeVenue, the opt-in locations:drift-sweep --refresh-geocode)
 * are out of this endpoint's scope (D378).
 */
describe('Retired POST /api/v1/geocode', function () {
    it('answers 405 to an anonymous caller and sends nothing to Nominatim', function () {
        // 405, not 404: no POST route matches the path any more, and the
        // router answers a path that exists under another verb with Method Not
        // Allowed — the GET-only bare-path catch-all in routes/web.php matches
        // every path. A 404 would need a tombstone route that keeps the path in
        // the route table, which is the opposite of retiring it. Either way no
        // redirect, no body, no coordinates.
        postJson('/api/v1/geocode', ['query' => 'Berlin'])
            ->assertMethodNotAllowed();

        // tests/TestCase.php runs Http::preventStrayRequests(), so a request
        // that reached Nominatim would already fail the test; this keeps the
        // "nothing left the app" fact explicit in the failure message.
        Http::assertNothingSent();
    });

    it('no longer registers a route named api.geocode', function () {
        expect(Route::getRoutes()->hasNamedRoute('api.geocode'))->toBeFalse()
            ->and(Route::getRoutes()->getByName('api.geocode'))->toBeNull();
    });

    it('answers 404, not a redirect, to the legacy GET /api/geocode', function () {
        // Neither the old 301 to /api/v1/geocode nor a locale redirect to
        // /en/api/geocode: the bare-path catch-all in routes/web.php aborts
        // 404 for everything under api/.
        $this->get('/api/geocode')
            ->assertNotFound();
    });

    it('answers 405, not a redirect, to the legacy POST /api/geocode', function () {
        // Same router behaviour as the retired path itself; the legacy 301 that
        // used to forward to /api/v1/geocode is gone.
        postJson('/api/geocode', ['query' => 'Berlin'])
            ->assertMethodNotAllowed();

        Http::assertNothingSent();
    });

    it('still answers the registry-only replacement GET /api/v1/cities/suggest', function () {
        getJson('/api/v1/cities/suggest?q=Berlin')
            ->assertOk()
            ->assertJsonStructure(['suggestions']);

        Http::assertNothingSent();
    });
});
