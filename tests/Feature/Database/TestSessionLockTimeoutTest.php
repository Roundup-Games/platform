<?php

use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| A test's database session does not wait forever for a lock
|--------------------------------------------------------------------------
|
| tests/bootstrap.php bounds the lock wait of every session the test role
| opens. Postgres waits forever by default, and a wait that never ends
| stops its runner — and under --parallel, the workers queued behind it —
| with nothing left to say why. On 2026-12-07 one test held a unique key in
| its own transaction and inserted the same key from a second connection:
| the insert waited nine hours, until the process was killed by hand.
|
| Five minutes: far above any wait a test makes on purpose (the registry
| locks in tests/Pest.php are held for seconds, the longest for about two
| minutes), and short against a wait that would never end.
*/

/**
 * A session of the test role, opened as any worker's or a test's own side
 * connection is opened: nothing set on it by hand.
 */
function testRoleSession(): PDO
{
    $pgsql = config('database.connections.pgsql');

    return new PDO(
        sprintf('pgsql:host=%s;port=%s;dbname=%s', $pgsql['host'], $pgsql['port'], $pgsql['database']),
        $pgsql['username'],
        $pgsql['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

it('gives every session of the test role five minutes for a lock, and no longer', function () {
    expect(DB::selectOne('SHOW lock_timeout')->lock_timeout)->toBe('5min')
        ->and(testRoleSession()->query('SHOW lock_timeout')->fetchColumn())->toBe('5min');
});

it('fails a wait that outlasts the limit instead of hanging, on a lock and on a unique key alike', function (string $wait) {
    // The test's own transaction holds both until it rolls back.
    DB::statement('SELECT pg_advisory_xact_lock(?)', [1651365499]);
    DB::table('password_reset_tokens')->insert([
        'email' => 'lock-wait-probe@example.org',
        'token' => 'probe',
        'created_at' => now(),
    ]);

    $session = testRoleSession();
    // One second here, not five minutes: this proves the failure, not the patience.
    $session->exec("SET lock_timeout = '1s'");

    $startedAt = microtime(true);

    try {
        if ($wait === 'lock') {
            $session->query('SELECT pg_advisory_xact_lock(1651365499)');
        } else {
            $session->exec("INSERT INTO password_reset_tokens (email, token, created_at) VALUES ('lock-wait-probe@example.org', 'probe', NOW())");
        }

        $this->fail("The wait for {$wait} did not fail.");
    } catch (PDOException $failure) {
        expect($failure->errorInfo[0])->toBe('55P03')
            ->and($failure->getMessage())->toContain('lock timeout')
            ->and(microtime(true) - $startedAt)->toBeLessThan(10.0);
    } finally {
        $session = null;
    }
})->with([
    'an advisory lock' => ['lock'],
    'a unique key' => ['key'],
]);
