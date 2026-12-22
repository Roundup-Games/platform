<?php

use App\Exceptions\BggApiException;
use App\Services\BggClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
|--------------------------------------------------------------------------
| BggClient: pacing and rate limits
|--------------------------------------------------------------------------
|
| The weekly sync of 2026-12-21 was cut off by BoardGameGeek after 28
| seconds: 41 requests, then HTTP 429, and 1,419 of 2,239 game systems left
| unsynced for the week. The client was configured to space its requests two
| seconds apart, but kept that clock in a local variable that every call
| reset — the spacing held only between retries of one request, never
| between one request and the next. Requests left as fast as BGG answered.
| These tests hold the client to the spacing, and to what it does when BGG
| refuses anyway.
|
| Every wait goes through an injected sleeper, so these tests record waits
| instead of sleeping.
*/

/**
 * A client whose waits are appended to $waits instead of slept.
 *
 * @param  list<float>  $waits
 */
function clientRecordingWaits(array &$waits, int $spacing = 0): BggClient
{
    return new BggClient(
        baseUrl: 'https://boardgamegeek.com/xmlapi2',
        rateLimitSeconds: $spacing,
        retrySleepSeconds: 0,
        sleep: static function (float $seconds) use (&$waits): void {
            $waits[] = $seconds;
        },
    );
}

it('spaces consecutive requests apart by the configured interval', function () {
    Http::fake(fn () => Http::response('<items/>', 200));
    $waits = [];
    $client = clientRecordingWaits($waits, spacing: 2);

    $client->fetchThing([13]);
    $client->fetchThing([27]);
    $client->fetchThing([42]);

    Http::assertSentCount(3);

    // The first request leaves at once; each later one waits out the interval.
    expect($waits)->toHaveCount(2)
        ->and($waits[0])->toBeGreaterThanOrEqual(1.9)
        ->and($waits[1])->toBeGreaterThanOrEqual(1.9);
});

it('waits out a rate limit when a bulk fetch is told to, honouring Retry-After', function () {
    $calls = 0;
    Http::fake(function () use (&$calls) {
        $calls++;

        return $calls === 1
            ? Http::response('Slow down', 429, ['Retry-After' => '30'])
            : Http::response('<items/>', 200);
    });
    $waits = [];
    $client = clientRecordingWaits($waits);

    expect($client->fetchThing([13], waitForRateLimit: true))->toBe('<items/>')
        ->and($calls)->toBe(2)
        ->and($waits)->toBe([30.0]);
});

it('backs off on its own when a rate limit does not say how long to wait', function () {
    $calls = 0;
    Http::fake(function () use (&$calls) {
        $calls++;

        return $calls <= 2
            ? Http::response('Slow down', 429)
            : Http::response('<items/>', 200);
    });
    $waits = [];
    $client = clientRecordingWaits($waits);

    expect($client->fetchThing([13], waitForRateLimit: true))->toBe('<items/>')
        ->and($calls)->toBe(3)
        ->and($waits)->toBe([30.0, 60.0]);
});

it('grants a long Retry-After no more than a minute', function () {
    $calls = 0;
    Http::fake(function () use (&$calls) {
        $calls++;

        return $calls === 1
            ? Http::response('Slow down', 429, ['Retry-After' => '90'])
            : Http::response('<items/>', 200);
    });
    $waits = [];
    $client = clientRecordingWaits($waits);

    $client->fetchThing([13], waitForRateLimit: true);

    expect($waits)->toBe([60.0]);
});

it('reads a Retry-After given as a date', function () {
    $this->travelTo('2026-12-21 03:00:00');
    Http::fake(fn () => Http::response('Slow down', 429, [
        'Retry-After' => 'Mon, 21 Dec 2026 03:00:45 GMT',
    ]));
    $waits = [];
    $client = clientRecordingWaits($waits);

    try {
        $client->fetchThing([13], waitForRateLimit: true);
        $this->fail('The refusal should have thrown after its waits.');
    } catch (BggApiException $e) {
        expect($e->isRateLimited())->toBeTrue();
    }

    expect($waits)->toBe([45.0, 60.0]);
});

it('refuses at once when BGG asks for a wait longer than its ceiling', function () {
    $calls = 0;
    Http::fake(function () use (&$calls) {
        $calls++;

        return Http::response('Slow down', 429, ['Retry-After' => '600']);
    });
    $waits = [];
    $client = clientRecordingWaits($waits);

    expect(fn () => $client->fetchThing([13], waitForRateLimit: true))->toThrow(BggApiException::class)
        ->and($calls)->toBe(1)
        ->and($waits)->toBe([]);
});

it('gives up on a rate limit that outlasts its two waits, and says that is what happened', function () {
    $calls = 0;
    Http::fake(function () use (&$calls) {
        $calls++;

        return Http::response('Slow down', 429);
    });
    $waits = [];
    $client = clientRecordingWaits($waits);

    try {
        $client->fetchThing([13], waitForRateLimit: true);
        $this->fail('A third refusal should have thrown.');
    } catch (BggApiException $e) {
        expect($e->isRateLimited())->toBeTrue()
            ->and($e->status)->toBe(429);
    }

    expect($calls)->toBe(3)
        ->and($waits)->toBe([30.0, 60.0]);
});

it('fails fast on a rate limit when the caller did not ask it to wait', function () {
    $calls = 0;
    Http::fake(function () use (&$calls) {
        $calls++;

        return Http::response('Slow down', 429);
    });
    $waits = [];
    $client = clientRecordingWaits($waits);

    expect(fn () => $client->fetchThing([13]))->toThrow(BggApiException::class)
        ->and($calls)->toBe(1)
        ->and($waits)->toBe([]);
});

it('gives the requests after a rate limit more room', function () {
    $calls = 0;
    Http::fake(function () use (&$calls) {
        $calls++;

        return $calls === 1
            ? Http::response('Slow down', 429, ['Retry-After' => '5'])
            : Http::response('<items/>', 200);
    });
    $waits = [];
    $client = clientRecordingWaits($waits, spacing: 2);

    $client->fetchThing([13], waitForRateLimit: true);
    $client->fetchThing([27], waitForRateLimit: true);

    expect($calls)->toBe(3)
        // The rate-limit wait, then the doubled spacing before the next request.
        ->and($waits)->toHaveCount(2)
        ->and($waits[0])->toBe(30.0)
        ->and($waits[1])->toBeGreaterThanOrEqual(3.9);
});

it('still retries a cache miss, waiting between the attempts', function () {
    $calls = 0;
    Http::fake(function () use (&$calls) {
        $calls++;

        return $calls === 1
            ? Http::response('', 202)
            : Http::response('<items/>', 200);
    });
    $waits = [];
    $client = new BggClient(
        baseUrl: 'https://boardgamegeek.com/xmlapi2',
        rateLimitSeconds: 0,
        retrySleepSeconds: 5,
        sleep: static function (float $seconds) use (&$waits): void {
            $waits[] = $seconds;
        },
    );

    expect($client->fetchThing([13]))->toBe('<items/>')
        ->and($calls)->toBe(2)
        ->and($waits)->toBe([5.0]);
});

it('keeps every other failure exactly as it was', function (int $status, string $method) {
    Http::fake(fn (Request $request) => Http::response('no', $status));
    $waits = [];
    $client = clientRecordingWaits($waits);

    try {
        $client->fetchThing([13], waitForRateLimit: true);
        $this->fail("HTTP {$status} should have thrown.");
    } catch (BggApiException $e) {
        expect($e->isRateLimited())->toBe($method === 'rate limited')
            ->and($waits)->toBe([]);
    }
})->with([
    'a server error' => [500, 'other'],
    'forbidden' => [403, 'other'],
]);
