<?php

use App\Console\Commands\ObservabilityDigest;
use App\Mail\ObservabilityAlertMail;
use App\Models\AlertableError;
use App\Services\ClientErrorReport;
use Illuminate\Support\Facades\Mail;

/*
 * observability:digest — the daily summary half of the log-derived
 * alerting backbone (observability 2026-11-03). Contract: ONE email with
 * the unresolved rows (resolved_at null, most recent first, top 50),
 * grouped by level in the view with occurrence counts, and the
 * last_notified_at watermark on every included row.
 */

beforeEach(function () {
    Mail::fake();
});

it('emails unresolved rows grouped by level and watermarks every included row', function () {
    $error = AlertableError::factory()->critical('badges.sweep.user_failed')->seenAt(now()->subHour())->create();
    $warning = AlertableError::factory()->create([
        'message' => 'needs manual reconciliation',
        'message_hash' => hash('sha256', 'needs manual reconciliation'),
        'level' => 'WARNING',
        'last_seen_at' => now()->subHours(2),
        'first_seen_at' => now()->subHours(2),
    ]);

    $this->artisan(ObservabilityDigest::class)->assertSuccessful();

    Mail::assertQueued(ObservabilityAlertMail::class, 1);
    Mail::assertQueued(function (ObservabilityAlertMail $mail) {
        return $mail->type === 'digest'
            && count($mail->rows) === 2;
    });

    expect($error->fresh()->last_notified_at)->not->toBeNull()
        ->and($warning->fresh()->last_notified_at)->not->toBeNull();
});

it('excludes resolved rows from the digest', function () {
    AlertableError::factory()->resolved()->seenAt(now()->subHour())->create();

    $this->artisan(ObservabilityDigest::class)->assertSuccessful();

    Mail::assertNothingQueued();
    Mail::assertNothingSent();
});

it('caps the digest at the top 50 most recent rows and leaves the tail unwatermarked', function () {
    // 55 unresolved rows; the 5 oldest must fall off the cap untouched.
    AlertableError::factory()->count(55)->sequence(fn ($sequence) => [
        'message' => 'error number '.$sequence->index,
        'message_hash' => hash('sha256', 'error number '.$sequence->index),
        'last_seen_at' => now()->subHours(60 - $sequence->index),
        'first_seen_at' => now()->subHours(60 - $sequence->index),
    ])->create();

    $this->artisan(ObservabilityDigest::class)->assertSuccessful();

    Mail::assertQueued(function (ObservabilityAlertMail $mail) {
        return count($mail->rows) === 50;
    });

    expect(AlertableError::query()->whereNull('last_notified_at')->count())->toBe(5)
        // Index 0 is the OLDEST fixture (last_seen 60h ago) — it fell off
        // the top-50 cap and must keep its null watermark.
        ->and(AlertableError::query()->whereNull('last_notified_at')->where('message', 'error number 0')->exists())->toBeTrue()
        ->and(AlertableError::query()->whereNull('last_notified_at')->where('message', 'error number 4')->exists())->toBeTrue()
        ->and(AlertableError::query()->whereNull('last_notified_at')->where('message', 'error number 5')->exists())->toBeFalse();
});

it('sends the digest to the configured ops recipients', function () {
    config(['observability.ops_recipients' => ['ops@roundup.games', 'oncall@roundup.games']]);

    AlertableError::factory()->critical('badges.sweep.user_failed')->seenAt(now()->subHour())->create();

    $this->artisan(ObservabilityDigest::class)->assertSuccessful();

    Mail::assertQueued(function (ObservabilityAlertMail $mail) {
        return $mail->hasTo('ops@roundup.games') && $mail->hasTo('oncall@roundup.games');
    });
});

it('keeps ops_recipients as a non-empty list of trimmed strings', function () {
    $recipients = config('observability.ops_recipients');

    expect($recipients)->toBeArray()
        ->and($recipients)->each->toBeString()
        ->and(array_filter($recipients, fn (string $r): bool => trim($r) === ''))->toBeEmpty()
        ->and($recipients)->not->toBeEmpty();
});

it('sends nothing when there is nothing unresolved', function () {
    $this->artisan(ObservabilityDigest::class)->assertSuccessful();

    Mail::assertNothingQueued();
    Mail::assertNothingSent();
});

it('keeps at most ten browser-side errors in the digest so they cannot push server errors out', function () {
    // Browser errors are filed per distinct error; one misbehaving browser
    // extension can add dozens in a day. 30 of them against 25 server
    // errors: the digest holds the 10 most recent browser errors, all 25
    // server errors, and says how many browser errors it left out.
    AlertableError::factory()->count(30)->sequence(fn ($sequence) => [
        'message' => 'js.runtime_error TypeError: extension hiccup '.$sequence->index,
        'message_hash' => hash('sha256', 'browser '.$sequence->index),
        'last_seen_at' => now()->subMinutes($sequence->index),
        'first_seen_at' => now()->subMinutes($sequence->index),
    ])->create();
    AlertableError::factory()->count(25)->sequence(fn ($sequence) => [
        'message' => 'server.error number '.$sequence->index,
        'message_hash' => hash('sha256', 'server '.$sequence->index),
        'last_seen_at' => now()->subMinutes($sequence->index),
        'first_seen_at' => now()->subMinutes($sequence->index),
    ])->create();

    $this->artisan(ObservabilityDigest::class)->assertSuccessful();

    Mail::assertQueued(function (ObservabilityAlertMail $mail) {
        $browser = collect($mail->rows)->filter(fn (AlertableError $row): bool => ClientErrorReport::isClientError($row->message));

        return count($mail->rows) === 35
            && $browser->count() === 10
            && $mail->clientErrorsOmitted === 20;
    });

    // The 20 oldest browser errors are the rows left out, and they stay unwatermarked.
    expect(AlertableError::query()->whereNull('last_notified_at')->count())->toBe(20)
        ->and(AlertableError::query()->whereNull('last_notified_at')->where('message', 'not like', 'js.runtime_error%')->count())->toBe(0)
        ->and(AlertableError::query()->whereNull('last_notified_at')->where('message', 'like', 'js.runtime_error%')->where('last_seen_at', '>=', now()->subMinutes(9))->count())->toBe(0);
});

it('says in the digest how many browser-side errors it left out', function () {
    $row = AlertableError::factory()->critical('badges.sweep.user_failed')->seenAt(now()->subHour())->create();

    $rendered = (new ObservabilityAlertMail('digest', [$row], clientErrorsOmitted: 20))->render();

    expect($rendered)->toContain('20 more browser-side error(s)');
});

it('renders the digest mail grouped by level', function () {
    $error = AlertableError::factory()->critical('badges.sweep.user_failed')->seenAt(now()->subHour())->create();
    $warning = AlertableError::factory()->create([
        'message' => 'benign warning',
        'message_hash' => hash('sha256', 'benign warning'),
        'level' => 'WARNING',
        'last_seen_at' => now()->subHours(2),
        'first_seen_at' => now()->subHours(2),
    ]);

    $rendered = (new ObservabilityAlertMail('digest', [$error, $warning]))->render();

    expect($rendered)->toContain('Observability digest')
        ->and($rendered)->toContain('ERROR')
        ->and($rendered)->toContain('WARNING')
        ->and($rendered)->toContain('badges.sweep.user_failed');
});
