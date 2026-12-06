<?php

use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Traits\CapturesLogRecords;

//
// Consent-independent client runtime-error beacon (POST /client-errors).
// Guest-accessible BY DESIGN: posthog-js only captures exceptions for
// consented sessions, so this endpoint is the only visibility into runtime
// errors from non-consenting users. CSRF is bypassed in tests via
// PreventRequestForgery::runningUnitTests(); in production the beacon sends
// the X-CSRF-TOKEN header from the layout meta tag.
//
// The throttle budget is per-IP in tests (every request originates from
// 127.0.0.1 and shares the array-cache bucket for the whole worker), so the
// flood test clears the bucket before AND after to avoid leaking budget
// into later tests (TimezoneBeaconTest precedent, keyed differently there).
//

uses(CapturesLogRecords::class);

beforeEach(function () {
    $this->captureLogRecords();

    RateLimiter::clear('client-errors:127.0.0.1');
});

afterEach(function () {
    RateLimiter::clear('client-errors:127.0.0.1');
});

function clientErrorPayload(): array
{
    return [
        'message' => 'Uncaught TypeError: Cannot read properties of null',
        'file' => 'https://roundup.games/assets/app-abc123.js',
        'line' => 42,
        'col' => 17,
        'digest' => '3f2a91c0',
        'page' => '/de/games',
    ];
}

it('accepts a valid runtime-error report from a guest and logs it', function () {
    $this->postJson(route('client-errors.report'), clientErrorPayload())
        ->assertNoContent();

    $record = $this->logRecordStartingWith('js.runtime_error');

    expect($record)->not->toBeNull()
        ->and($record['level_name'])->toBe('ERROR')
        ->and($record['context']['message'])->toBe(clientErrorPayload()['message'])
        ->and($record['context']['file'])->toBe(clientErrorPayload()['file'])
        ->and($record['context']['page'])->toBe('/de/games')
        ->and($record['context']['ip_hash'])->toMatch('/^[0-9a-f]{64}$/');
});

it('never logs the full stack or user identifiers — only the digest fingerprint', function () {
    $this->postJson(route('client-errors.report'), clientErrorPayload())
        ->assertNoContent();

    $context = $this->logRecordStartingWith('js.runtime_error')['context'];

    expect($context)->not->toHaveKey('stack')
        ->and($context)->not->toHaveKey('stack_digest')
        ->and($context)->not->toHaveKey('ip')
        ->and($context)->not->toHaveKey('user_id')
        ->and($context['digest'])->toBe('3f2a91c0');
});

it('rejects junk payloads with 422 and logs nothing', function () {
    $this->postJson(route('client-errors.report'), [])
        ->assertStatus(422);

    $this->postJson(route('client-errors.report'), array_merge(clientErrorPayload(), [
        'line' => -1,
    ]))->assertStatus(422);

    expect($this->logRecords())->toBeEmpty();
});

it('files each distinct browser error under its own message', function () {
    // Until 2026-12-06 every browser error landed in ONE register row that
    // kept only the first report ever seen: 130 occurrences in four weeks,
    // with no way to tell a real bug from a browser extension's hiccup.
    $this->postJson(route('client-errors.report'), array_merge(clientErrorPayload(), [
        'message' => 'TypeError: Cannot read properties of undefined (reading \'length\')',
    ]))->assertNoContent();
    $this->postJson(route('client-errors.report'), array_merge(clientErrorPayload(), [
        'message' => 'ReferenceError: toggleMenu is not defined',
    ]))->assertNoContent();

    $messages = array_column(array_filter($this->logRecords(), fn (array $record): bool => str_starts_with($record['message'], 'js.runtime_error')), 'message');

    expect($messages)->toBe([
        'js.runtime_error TypeError: Cannot read properties of undefined (reading \'length\')',
        'js.runtime_error ReferenceError: toggleMenu is not defined',
    ]);
});

it('groups one error across the ids and pages it varies with', function () {
    $this->postJson(route('client-errors.report'), array_merge(clientErrorPayload(), ['message' => 'Failed to load game 123', 'page' => '/en/games/123']))
        ->assertNoContent();
    $this->postJson(route('client-errors.report'), array_merge(clientErrorPayload(), ['message' => 'Failed to load game 98765', 'page' => '/de/games/98765']))
        ->assertNoContent();

    $records = array_values(array_filter($this->logRecords(), fn (array $record): bool => $record['message'] === 'js.runtime_error Failed to load game #'));

    expect($records)->toHaveCount(2)
        ->and($records[0]['context']['message'])->toBe('Failed to load game 123')
        ->and($records[1]['context']['page'])->toBe('/de/games/98765');
});

it('drops the visitor\'s own geolocation outcomes instead of filing them as application errors', function () {
    // The first report ever registered was exactly this: a device that did
    // not answer a position request. Nothing in the application failed.
    foreach (['Location request timed out.', 'User denied Geolocation', 'Location information is unavailable.'] as $message) {
        $this->postJson(route('client-errors.report'), array_merge(clientErrorPayload(), ['message' => $message, 'file' => null, 'digest' => 'f60aaff8']))
            ->assertNoContent();
    }

    expect($this->logRecords())->toBeEmpty();
});

it('drops errors thrown inside browser extensions', function () {
    $this->postJson(route('client-errors.report'), array_merge(clientErrorPayload(), [
        'message' => 'TypeError: Cannot read properties of null',
        'file' => 'chrome-extension://hmhjbdeflabpehokmocdelbaakhmLmmk/inject.js',
    ]))->assertNoContent();

    expect($this->logRecords())->toBeEmpty();
});

it('keeps an error that arrives without a source, such as an unhandled rejection', function () {
    $this->postJson(route('client-errors.report'), array_merge(clientErrorPayload(), ['file' => null, 'line' => null, 'col' => null]))
        ->assertNoContent();

    $record = $this->logRecordStartingWith('js.runtime_error');

    expect($record)->not->toBeNull()
        ->and($record['message'])->toBe('js.runtime_error Uncaught TypeError: Cannot read properties of null')
        ->and($record['context']['file'])->toBeNull();
});

it('requires no authentication and also accepts signed-in members', function () {
    $user = User::factory()->create();

    $this->postJson(route('client-errors.report'), clientErrorPayload())
        ->assertNoContent();

    $this->actingAs($user)
        ->postJson(route('client-errors.report'), clientErrorPayload())
        ->assertNoContent();

    expect($this->logRecordStartingWith('js.runtime_error'))->not->toBeNull();
});

it('throttles report floods within the same minute', function () {
    for ($report = 0; $report < 10; $report++) {
        $this->postJson(route('client-errors.report'), clientErrorPayload())
            ->assertNoContent();
    }

    $this->postJson(route('client-errors.report'), clientErrorPayload())
        ->assertStatus(429);
});
