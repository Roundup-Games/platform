<?php

use Illuminate\Database\QueryException;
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

/*
 * The registry locks are the exception, and the only one. They are the
 * suite's queue — tests stand in line for them on purpose — and on CI's
 * runners the longest holder (the demo seeder's badge sweep, which takes
 * both) runs for several minutes. Under the role's five minutes the waiters
 * were cancelled first: nightly run 48147653374 (2026-12-08) failed
 * DemoSeedCommandTest and DemoSeedContentTest that way, behind that holder.
 * So the wait for a registry lock has a clock of its own, and only that
 * wait: once the lock is the test's, the session is back on the role's.
 */
dataset('the registry locks', [
    'the badge lock' => [fn () => serializeBadgeDefinitionWrites(), 1651365401],
    'the city lock' => [fn () => serializeCityRegistryWrites(), 1651365402],
]);

it('waits for a registry lock on the queue\'s clock, not the role\'s', function (Closure $take, int $key) {
    // One test ahead in the queue.
    $holder = testRoleSession();
    $holder->exec('BEGIN');
    $holder->exec("SELECT pg_advisory_xact_lock({$key})");

    // One second here, not thirty minutes: this proves which clock the wait
    // runs on. Under the role's five it would outlast the assertion below.
    putenv('TEST_REGISTRY_LOCK_WAIT=1s');

    $startedAt = microtime(true);

    // A savepoint: the cancelled statement aborts the transaction it runs in.
    DB::beginTransaction();

    try {
        $take();

        $this->fail('The registry lock was granted although another session holds it.');
    } catch (QueryException $failure) {
        expect($failure->getCode())->toBe('55P03')
            ->and($failure->getMessage())->toContain('lock timeout')
            ->and(microtime(true) - $startedAt)->toBeLessThan(10.0);
    } finally {
        DB::rollBack();
        putenv('TEST_REGISTRY_LOCK_WAIT');
        $holder->exec('ROLLBACK');
        $holder = null;
    }

    // The longer clock belonged to the wait alone.
    expect(DB::selectOne('SHOW lock_timeout')->lock_timeout)->toBe('5min');
})->with('the registry locks');

it('is back on the role\'s clock once the registry lock is the test\'s', function (Closure $take) {
    $take();

    $held = (int) DB::selectOne("SELECT COUNT(*) AS held FROM pg_locks WHERE locktype = 'advisory' AND pid = pg_backend_pid() AND granted")->held;

    expect($held)->toBe(1)
        ->and(DB::selectOne('SHOW lock_timeout')->lock_timeout)->toBe('5min');
})->with('the registry locks');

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
