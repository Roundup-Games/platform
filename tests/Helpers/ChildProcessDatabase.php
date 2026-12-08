<?php

namespace Tests\Helpers;

use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;

/**
 * A database of the test's own, for a process the test starts.
 *
 * A child process cannot see the test's transaction, so a test that needs one
 * to read rows has to commit them somewhere. Committed into the database every
 * --parallel worker shares, a row is every worker's row for as long as it
 * exists: on 2026-12-08 the demo seeder's memory-limit test held the seeder's
 * game systems — "catan", "gloomhaven", "ticket-to-ride", ... — for the length
 * of its child's run, and three tests on other workers failed on
 * game_systems_slug_unique (nightly run 48080342257; reproduced locally, 48 of
 * 48 inserts of a factory-made "Gloomhaven" in those seven seconds).
 *
 * So the child is given a database of its own: created here, prepared the way
 * tests/bootstrap.php prepares the shared one (migrated, then holding the
 * reference data), and dropped by the test. Nothing it needs is ever visible
 * to a neighbour. A run killed before drop() leaves the database behind to die
 * with the container, like the bootstrap's own leftovers.
 */
final class ChildProcessDatabase
{
    private ?PDO $maintenance;

    private function __construct(
        public readonly string $name,
        public readonly string $connection,
        PDO $maintenance,
    ) {
        $this->maintenance = $maintenance;
    }

    /**
     * Create the database and prepare it, and register it as the connection
     * $connection: the name the test, and only the test, reaches it by.
     *
     * The child process is pointed at it with environment().
     */
    public static function create(string $connection = 'child-process'): self
    {
        /** @var array{host: string, port: int|string, username: string, password: string} $server */
        $server = config('database.connections.'.config('database.default'));

        // Never the database itself: dropping it later needs nothing connected.
        $maintenance = new PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=postgres', $server['host'], $server['port']),
            $server['username'],
            $server['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 15],
        );

        // Lowercase letters, digits and underscores only: the name never needs quoting.
        $name = 'roundup_child_'.bin2hex(random_bytes(6));
        $maintenance->exec("CREATE DATABASE {$name}");

        // A connection of this name left by an earlier test is still open on
        // the database it named then.
        DB::purge($connection);
        config(["database.connections.{$connection}" => [...$server, 'database' => $name]]);

        $database = new self($name, $connection, $maintenance);

        try {
            $database->prepare();
        } catch (RuntimeException $failure) {
            $database->drop();

            throw $failure;
        }

        return $database;
    }

    /**
     * The environment a child process needs to open this database, as the
     * prefix of its command line — the variables tests/bootstrap.php sets for
     * the shared one, with this database in place of it.
     */
    public function environment(): string
    {
        $connection = config("database.connections.{$this->connection}");
        $variables = [
            'DB_CONNECTION' => (string) config('database.default'),
            'DB_HOST' => (string) $connection['host'],
            'DB_PORT' => (string) $connection['port'],
            'DB_DATABASE' => $this->name,
            'DB_USERNAME' => (string) $connection['username'],
            'DB_PASSWORD' => (string) $connection['password'],
            'APP_ENV' => (string) config('app.env'),
        ];

        $assignments = [];
        foreach ($variables as $key => $value) {
            $assignments[] = $key.'='.escapeshellarg($value);
        }

        return implode(' ', $assignments);
    }

    /**
     * Drop the database and forget the connection. Calling it again is nothing.
     */
    public function drop(): void
    {
        if ($this->maintenance === null) {
            return;
        }

        DB::purge($this->connection);
        $this->maintenance->exec("DROP DATABASE IF EXISTS {$this->name}");
        config(["database.connections.{$this->connection}" => null]);
        $this->maintenance = null;
    }

    /**
     * What tests/bootstrap.php does to the shared database, in its two
     * commands. On an empty database `migrate` loads database/schema's dump
     * rather than replaying every migration.
     */
    private function prepare(): void
    {
        $this->run('migrate --force --no-interaction');
        $this->run('tinker --execute='.escapeshellarg('Tests\\Helpers\\SeedSharedReferenceData::all();'));
    }

    private function run(string $arguments): void
    {
        $command = sprintf(
            '%s %s %s %s 2>&1',
            $this->environment(),
            escapeshellarg((string) PHP_BINARY),
            escapeshellarg((string) base_path('artisan')),
            $arguments,
        );

        exec($command, $output, $exit);

        if ($exit !== 0) {
            throw new RuntimeException(
                "Could not prepare database {$this->name}: `{$arguments}` exited with {$exit}\n".implode("\n", $output),
            );
        }
    }
}
