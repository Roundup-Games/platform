<?php

use App\Exceptions\BggApiException;
use App\Models\BggSyncLog;
use App\Models\GameSystem;
use App\Services\BggClient;
use App\Services\BggSyncService;
use App\Services\BggXmlParser;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
|--------------------------------------------------------------------------
| BggSyncService: a batch BoardGameGeek refuses
|--------------------------------------------------------------------------
|
| On 2026-12-21 one refused batch (HTTP 429) ended the weekly sync outright:
| 820 game systems refreshed, 1,419 left for the week, and the log row could
| only repeat the client's message. These tests hold the run to two things. A
| rate limit it can wait out costs the run a wait. A rate limit that outlasts
| the client's waits ends the run, and the log row then says how much was left.
*/

function oneGameXml(int $bggId, string $name): string
{
    return <<<XML
    <?xml version="1.0" encoding="UTF-8"?>
    <items termsofuse="https://boardgamegeek.com/xmlapi/termsofuse">
      <item type="boardgame" id="{$bggId}">
        <name type="primary" value="{$name}"/>
        <description>A game.</description>
        <yearpublished value="2020"/>
        <minplayers value="2"/>
        <maxplayers value="4"/>
        <maxplaytime value="60"/>
        <minage value="10"/>
        <statistics><ratings>
          <average value="7.00"/>
          <bayesaverage value="6.50"/>
          <usersrated value="100"/>
          <averageweight value="2.50"/>
          <ranks><rank type="subtype" id="1" name="boardgame" value="50"/></ranks>
        </ratings></statistics>
      </item>
    </items>
    XML;
}

/**
 * The service over a client whose waits are appended to $waits, one id per
 * batch so every id is one request.
 *
 * @param  list<float>  $waits
 */
function serviceRecordingWaits(array &$waits): BggSyncService
{
    $client = new BggClient(
        baseUrl: 'https://boardgamegeek.com/xmlapi2',
        rateLimitSeconds: 0,
        retrySleepSeconds: 0,
        sleep: static function (float $seconds) use (&$waits): void {
            $waits[] = $seconds;
        },
    );

    return new BggSyncService($client, new BggXmlParser, 1);
}

/**
 * Answer each request with its own game, or refuse the given call numbers.
 *
 * @param  array<int, int>  $refusedCalls  1-based numbers of the calls to refuse
 */
function fakeBggAnsweringEachId(array $refusedCalls, int $status = 429): void
{
    $calls = 0;
    Http::fake(function (Request $request) use (&$calls, $refusedCalls, $status) {
        $calls++;

        if (in_array($calls, $refusedCalls, true)) {
            return Http::response('Slow down', $status);
        }

        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $id = (int) ($query['id'] ?? 0);

        return Http::response(oneGameXml($id, "Game {$id}"), 200, ['Content-Type' => 'application/xml']);
    });
}

it('waits out a rate limit on one batch and goes on to sync everything', function () {
    fakeBggAnsweringEachId([2]);
    $waits = [];

    $result = serviceRecordingWaits($waits)->syncGameSystems([101, 102, 103]);

    expect($result->synced)->toBe(3)
        ->and($result->failed)->toBe(0)
        ->and($waits)->toBe([30.0])
        ->and(GameSystem::whereIn('bgg_id', [101, 102, 103])->count())->toBe(3)
        ->and(BggSyncLog::first()?->status)->toBe('success');
});

it('ends the run when BGG keeps refusing, and the log row says how much was left', function () {
    fakeBggAnsweringEachId([2, 3, 4]);
    $waits = [];
    // Built here, not inside the closure below: an arrow function captures
    // $waits by value, and the recorder would append to a copy.
    $service = serviceRecordingWaits($waits);

    expect(fn () => $service->syncGameSystems([101, 102, 103]))
        ->toThrow(BggApiException::class);

    $log = BggSyncLog::first();

    expect($waits)->toBe([30.0, 60.0])
        // What the run managed before the refusal is kept.
        ->and(GameSystem::where('bgg_id', 101)->exists())->toBeTrue()
        ->and(GameSystem::whereIn('bgg_id', [102, 103])->count())->toBe(0)
        ->and($log)->not->toBeNull()
        ->and($log->status)->toBe('failed')
        ->and($log->items_synced)->toBe(1)
        ->and($log->items_failed)->toBe(2)
        ->and($log->error_message)->toContain('rate limited')
        ->toContain('2 id(s) not fetched');
});

it('does not treat another refusal as a rate limit', function () {
    fakeBggAnsweringEachId([2], status: 500);
    $waits = [];
    $service = serviceRecordingWaits($waits);

    expect(fn () => $service->syncGameSystems([101, 102, 103]))
        ->toThrow(BggApiException::class);

    expect($waits)->toBe([])
        ->and(BggSyncLog::first()->status)->toBe('failed');
});
