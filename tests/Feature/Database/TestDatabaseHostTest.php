<?php

use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| The test database is reached over the IPv4 loopback
|--------------------------------------------------------------------------
|
| libpq resolves "localhost" to ::1 first, and Docker Desktop publishes
| container ports on IPv4 only. When the published port lies inside the
| client's own ephemeral range, the kernel can hand a connection that same
| port as its source port: the client then talks to itself and reads back its
| own SSL request — "SQLSTATE[08006] received invalid response to SSL
| negotiation", thrown from a test's first connection. Under --parallel a run
| makes thousands of connections a minute, and a full local run ended on it
| often enough (three of eight on 2026-12-13; two of those stopped a push).
|
| tests/bootstrap.php points Testcontainers at 127.0.0.1 instead, where no
| connection can meet its own port: 0 in 60,000 attempts, against 1 in 60,000
| on "localhost" (KNOWLEDGE L406).
*/

it('reaches the test database over 127.0.0.1, where no connection can meet its own port', function () {
    expect(config('database.connections.pgsql.host'))->toBe('127.0.0.1')
        // And the address is one the suite's own connection can use.
        ->and(DB::selectOne('SELECT 1 AS one')->one)->toBe(1);
});
