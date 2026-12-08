<?php

use App\Console\Dev\DemoSeedCommand;
use App\Models\GameSystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\AssertionFailedError;
use Spatie\Permission\Models\Permission;
use Tests\Helpers\ChildProcessDatabase;

/*
|--------------------------------------------------------------------------
| A process a test starts gets a database of its own
|--------------------------------------------------------------------------
|
| A child process cannot see the test's transaction, so a test that needs one
| to read rows has to commit them somewhere. Committed into the database every
| --parallel worker shares, a row is every worker's row for as long as it
| exists: on 2026-12-08 the demo seeder's memory-limit test held the seeder's
| game systems — "catan", "gloomhaven", "ticket-to-ride", ... — for the length
| of its child's run, and three tests on other workers failed on
| game_systems_slug_unique (nightly run 48080342257).
|
| Tests\Helpers\ChildProcessDatabase is where such a test commits instead, and
| seedDemoGameSystems() refuses to do it where the workers share.
*/

/**
 * The server's own list of databases, which no connection of a test shows.
 */
function databaseCatalogue(): PDO
{
    $pgsql = config('database.connections.pgsql');

    return new PDO(
        sprintf('pgsql:host=%s;port=%s;dbname=postgres', $pgsql['host'], $pgsql['port']),
        $pgsql['username'],
        $pgsql['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

it('gives a process the test starts a ready database no neighbour can see, and drops it', function () {
    $catalogue = count(DemoSeedCommand::BOARD_GAME_SLUGS) + count(DemoSeedCommand::TTRPG_SLUGS);
    $database = ChildProcessDatabase::create('catalogue-for-a-child');

    try {
        // A process started the way a test starts one lands in that database.
        exec($database->environment().' '.sprintf(
            '%s %s tinker --execute=%s 2>&1',
            escapeshellarg((string) PHP_BINARY),
            escapeshellarg((string) base_path('artisan')),
            escapeshellarg('echo DB::connection()->getDatabaseName();'),
        ), $output, $exit);

        expect($database->name)->not->toBe(DB::connection()->getDatabaseName())
            ->and($exit)->toBe(0, implode("\n", $output))
            // The name is unique to this database: the child could print it from nowhere else.
            ->and(implode("\n", $output))->toContain($database->name)
            // Prepared as tests/bootstrap.php prepares the shared database.
            ->and(Schema::connection('catalogue-for-a-child')->hasTable('game_systems'))->toBeTrue()
            ->and(Permission::on('catalogue-for-a-child')->count())->toBeGreaterThan(0)
            // Committed for the child alone.
            ->and(seedDemoGameSystems('catalogue-for-a-child'))->toHaveCount($catalogue)
            ->and(GameSystem::on('catalogue-for-a-child')->count())->toBe($catalogue)
            ->and(catalogueSeenBy(sharedDatabaseSession()))->toBe(0);
    } finally {
        $database->drop();
    }

    $exists = fn () => (int) databaseCatalogue()->query("SELECT COUNT(*) FROM pg_database WHERE datname = '{$database->name}'")->fetchColumn();

    expect($exists())->toBe(0);

    $database->drop();

    expect($exists())->toBe(0);
});

it('refuses the game-system catalogue a connection that leads back to the shared database', function () {
    // A second connection to the same database: what the seeder's test did
    // until 2026-12-08.
    config(['database.connections.looks-private' => config('database.connections.pgsql')]);

    expect(fn () => seedDemoGameSystems('looks-private'))
        ->toThrow(AssertionFailedError::class, 'database every parallel worker shares')
        ->and(GameSystem::where('slug', 'catan')->exists())->toBeFalse();
});

/**
 * How many of the catalogue's systems the given session can see.
 */
function catalogueSeenBy(PDO $session): int
{
    return (int) $session->query("SELECT COUNT(*) FROM game_systems WHERE slug IN ('gloomhaven', 'catan')")->fetchColumn();
}
