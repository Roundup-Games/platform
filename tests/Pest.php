<?php

use App\Console\Dev\DemoSeedCommand;
use App\Enums\ParticipantStatus;
use App\Enums\VenueType;
use App\Models\City;
use App\Models\Game;
use App\Models\GameSystem;
use App\Models\Location;
use App\Models\User;
use Carbon\Carbon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Features\SupportTesting\Testable;
use PHPUnit\Framework\Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Helpers\SeedSharedReferenceData;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| DatabaseTransactions wraps each test in a DB transaction for isolation.
| Schema migrations run once in bootstrap.php (before PHPUnit/Pest loads).
|
*/

/*
| Test directories that need DatabaseTransactions + locale defaults.
| Feature/ gets blanket coverage. Unit/ subdirectories that touch
| the DB, facades, or container are listed individually.
|
| Pure unit directories (Unit/Dto, Unit/Enums, Unit/Rules) don't
| need this config — they extend nothing and have no DB.
*/

/*
|--------------------------------------------------------------------------
| Shared per-test hooks (wired into every extend block below)
|--------------------------------------------------------------------------
|
| NOTE (2026-10-31, Pest 5): bare top-level beforeEach/afterEach hooks in
| Pest.php do NOT fire for files bound via pest()->extend()->in() — only
| the chained hooks run. Everything shared lives here and is attached
| explicitly to each extension, or it is dead code (the frozen-clock
| guard silently was, until this restructure).
*/

// Frozen-clock leak guard: Carbon::setTestNow() is static state no
// framework teardown resets — a test that freezes time and fails mid-way
// leaked the frozen clock into every later test in the same worker.
$frozenClockGuard = function (): void {
    Carbon::setTestNow();
};

// Optional per-test profiling (TEST_PROFILE=1): appends one CSV row per
// test — duration, DB query count (DB::listen on the test's own
// connection) and memory delta — to TEST_PROFILE_FILE. Pair with a
// sequential --log-junit run (authoritative time + assertion counts);
// the datasets join on test name (harness performance report, 2026-10-31).
// Zero overhead when the env var is absent.
$profileBeforeEach = null;
$profileAfterEach = null;
if (getenv('TEST_PROFILE') === '1') {
    $profileFile = getenv('TEST_PROFILE_FILE') ?: sys_get_temp_dir().'/test-profile.csv';
    $profileState = (object) ['t0' => 0.0, 'queries' => 0, 'mem0' => 0];

    if (! is_file($profileFile)) {
        @file_put_contents($profileFile, "file,test,duration_ms,queries,mem_delta_kb\n");
    }

    $profileBeforeEach = function () use ($profileState): void {
        $profileState->t0 = microtime(true);
        $profileState->queries = 0;
        $profileState->mem0 = memory_get_usage(true);

        try {
            DB::listen(function () use ($profileState): void {
                $profileState->queries++;
            });
        } catch (Throwable) {
            // Pure unit tests without a booted container — nothing to count.
        }
    };

    $profileAfterEach = function () use ($profileState, $profileFile): void {
        $durationMs = (microtime(true) - $profileState->t0) * 1000;
        $memDeltaKb = (int) ((memory_get_usage(true) - $profileState->mem0) / 1024);

        $file = 'unknown';
        $test = 'unknown';
        try {
            $file = (string) (new ReflectionClass($this))->getFileName();
            $test = method_exists($this, 'name') ? $this->name() : $this->getName(false);
        } catch (Throwable) {
            // Keep the fallback names — the row still carries timing/queries.
        }

        @file_put_contents(
            $profileFile,
            sprintf('%s,%s,%.1f,%d,%d', $file, str_replace(',', ';', $test), $durationMs, $profileState->queries, $memDeltaKb).PHP_EOL,
            FILE_APPEND,
        );
    };
}

$unitDirsNeedingTransactions = [
    'Unit/SEO',
    'Unit/Services',
    // Moved here from the container-only list (M083/S02-T04): the dir now
    // hosts GoogleCalendarClientTest, whose refresh/revocation cases persist
    // connection rows — DatabaseTransactions is the honest wiring for that.
    'Unit/Calendar',
];

$featureExtension = pest()->extend(TestCase::class)
    ->use(DatabaseTransactions::class)
    ->beforeEach(function () {
        URL::defaults(['locale' => 'en']);
    })
    ->afterEach($frozenClockGuard);

if ($profileBeforeEach !== null) {
    // Profiling rides along on the SAME extension (a second extend on the
    // same dir throws TestCaseAlreadyInUse in Pest 5).
    $featureExtension = $featureExtension
        ->beforeEach($profileBeforeEach)
        ->afterEach($profileAfterEach);
}

$featureExtension->in('Feature');

/*
| tests/Feature/Migrations runs REAL DDL (dropColumn + guarded up()) inside
| DatabaseTransactions on the SHARED parallel database. DDL's
| AccessExclusive locks deadlock sibling --parallel workers as innocent
| victims (SQLSTATE 40P01, seen 2026-11-01 — three gated-push blocks), so
| the directory is excluded from --parallel distribution and run as a
| serial tail by pre-push/CI (--group=ddl-serial). Mechanism: UsesCall::in()
| globs relative to tests/ and applies the group to EVERY test file under
| the directory target — future files added there are covered automatically
| (per-test ->group() chaining would not be).
*/
uses()->group('ddl-serial')->in('Feature/Migrations');

/*
| Heavy, rarely-relevant clusters deferred OFF the default CI/pre-push path
| (M077/S04 — validated in S01/T03 with runtime + change-frequency evidence):
| demo-environment proofs, BGG integration, and Filament UAT walkthroughs.
| They run (a) every night via .github/workflows/nightly.yml and (b) in CI
| whenever their app-side paths change (path-triggered deferred-tests step).
| Mechanism identical to ddl-serial above: UsesCall::in() file targets,
| globs relative to tests/. Keep this list and the ci.yml/pre-push.sh
| path-trigger sets in sync.
*/
uses()->group('nightly')->in(
    'Feature/Console/DemoSeedCommandTest.php',
    'Feature/Console/DemoSeedBadgesTest.php',
    'Feature/Console/DemoEnvironmentGuardTest.php',
    'Feature/Badges/DemoCohortProofTest.php',
    'Feature/Services/BggSyncTest.php',
    'Feature/Services/GameSystemRequestServiceBggSyncTest.php',
    'Feature/Services/BggSyncServiceTaxonomyTest.php',
    'Feature/Console/BggWeeklySyncTest.php',
    'Feature/Filament/AdminResourceSmokeTest.php',
    'Feature/Filament/SignupAttributionUatTest.php',
    'Feature/Filament/ScheduledTasksPageTest.php',
);

foreach ($unitDirsNeedingTransactions as $dir) {
    pest()->extend(TestCase::class)
        ->use(DatabaseTransactions::class)
        ->beforeEach(function () {
            URL::defaults(['locale' => 'en']);
        })
        ->afterEach($frozenClockGuard)
        ->in($dir);
}

/*
| Unit dirs that need a booted Laravel container (config, translator, Blade,
| views) but do NOT touch the database. They get TestCase + locale defaults
| but NO DatabaseTransactions, avoiding ~50ms of per-test BEGIN/ROLLBACK
| overhead to Testcontainers for tests that never write a row.
|
| ⚠️ LEAK RISK: any test added here that writes to the DB will NOT be wrapped
| in a transaction and will leak into every subsequent test in the suite —
| the same failure mode as a PHPUnit-style class missing the trait (MEM755).
| Only add verified pure-logic, DB-free tests to these directories.
*/
$unitDirsContainerOnly = [
    'Unit/Helpers',
    'Unit/PostHog',
    'Unit/Notifications',
    'Unit/Support',
];

foreach ($unitDirsContainerOnly as $dir) {
    pest()->extend(TestCase::class)
        ->beforeEach(function () {
            URL::defaults(['locale' => 'en']);
            // Mechanical leak guard: these dirs opt out of DatabaseTransactions
            // for speed. Enable the query log so the afterEach assertion can
            // catch any future DB write that would silently leak across the
            // suite (and across --parallel sibling workers).
            DB::enableQueryLog();
        })
        ->afterEach(function () use ($frozenClockGuard) {
            $writes = array_filter(
                DB::getQueryLog(),
                fn (array $q) => (bool) preg_match(
                    '/^\s*(insert|update|delete|create|drop|alter|truncate|replace|merge|upsert)\b/i',
                    $q['query'] ?? ''
                )
            );
            DB::disableQueryLog();
            $frozenClockGuard();
            expect($writes)->toBeEmpty(
                'DB write leaked from a container-only Unit test (no DatabaseTransactions). '
                .'Move this test into Unit/Services or Unit/SEO, or add DatabaseTransactions.'
            );
        })
        ->in($dir);
}

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * Seed all permissions from the RoleSeeder for testing.
 * Uses a fixed team_id=1 context since Spatie teams requires a non-null team_id
 * for direct permission assignment via givePermissionTo().
 */
function seedPermissions()
{
    app()[PermissionRegistrar::class]->forgetCachedPermissions();

    // Rows are pre-seeded COMMITTED at container bootstrap
    // (Tests\Helpers\SeedSharedReferenceData, via tests/bootstrap.php), so
    // under --parallel this degrades to read-only lookups — per-test
    // firstOrCreate insert storms deadlocked concurrent workers
    // (permissions_name_guard_name_unique, 2026-10-31).
    SeedSharedReferenceData::permissions();

    app()[PermissionRegistrar::class]->forgetCachedPermissions();
}

/**
 * Seed the roles from RoleSeeder, each with their permissions.
 */
function seedRoles()
{
    seedPermissions();

    SeedSharedReferenceData::roleSyncs();

    app()[PermissionRegistrar::class]->forgetCachedPermissions();
}

/**
 * The tiles a stats widget renders, as plain arrays — label, value,
 * description, colour and link — read from the Stat objects rather than
 * from markup, so a test can pin a number without matching it in the text
 * around it.
 *
 * @param  class-string<StatsOverviewWidget>  $widget
 * @return list<array{label: mixed, value: mixed, description: mixed, color: mixed, url: mixed}>
 */
function dashboardStats(string $widget): array
{
    $component = Livewire\Livewire::test($widget)->instance();

    /** @var list<Stat> $stats */
    $stats = (new ReflectionMethod($component, 'getStats'))->invoke($component);

    return array_map(static fn ($stat): array => [
        'label' => $stat->getLabel(),
        'value' => $stat->getValue(),
        'description' => $stat->getDescription(),
        'color' => $stat->getColor(),
        'url' => $stat->getUrl(),
    ], $stats);
}

/**
 * One tile of a stats widget, by its label.
 *
 * @param  class-string<StatsOverviewWidget>  $widget
 * @return array{label: mixed, value: mixed, description: mixed, color: mixed, url: mixed}
 */
function dashboardStat(string $widget, string $label): array
{
    foreach (dashboardStats($widget) as $stat) {
        if ($stat['label'] === $label) {
            return $stat;
        }
    }

    throw new RuntimeException("No tile labelled [{$label}] on {$widget}.");
}

/**
 * A connection to the database every parallel worker shares, inside no test
 * transaction: what a worker in another process sees. It is the only view
 * that shows whether a test has committed something: the test's own
 * connection sits inside its transaction, where a committed row and an
 * uncommitted one look the same.
 */
function sharedDatabaseSession(): PDO
{
    $pgsql = config('database.connections.pgsql');

    return new PDO(
        sprintf('pgsql:host=%s;port=%s;dbname=%s', $pgsql['host'], $pgsql['port'], $pgsql['database']),
        $pgsql['username'],
        $pgsql['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

/**
 * Provision the game systems demo:seed resolves by slug — its own public
 * constants are the provisioning contract. Shared by DemoCohortProofTest and
 * DemoSeedCommandTest (defined here so --parallel workers in either file see
 * it; the two files previously carried identical copies).
 *
 * On a connection of its own the rows are committed rather than part of the
 * test's transaction, which a process the test starts can see. Returns the
 * slugs it created, for the caller to remove. Never call it on both the
 * default connection and such a connection in one test: the committed insert
 * then waits on the transaction's uncommitted row with the same unique slug
 * for as long as the transaction lives (the life of the test).
 *
 * That connection must lead to a database no other worker uses, which
 * Tests\Helpers\ChildProcessDatabase gives a process a test starts. One that
 * leads back to the shared database is refused: there the catalogue is every
 * worker's for as long as it exists, and other tests create its systems by
 * name — "catan", "gloomhaven", "ticket-to-ride" (2026-12-08, nightly run
 * 48080342257).
 *
 * @return list<string>
 */
function seedDemoGameSystems(?string $connection = null)
{
    $shared = config('database.connections.'.config('database.default').'.database');

    if ($connection !== null && config("database.connections.{$connection}.database") === $shared) {
        Assert::fail(
            "seedDemoGameSystems('{$connection}') would commit the game systems into the database every parallel worker shares. "
            .'Give the process a database of its own (Tests\\Helpers\\ChildProcessDatabase), or leave the connection out.',
        );
    }

    $created = [];

    $write = function (array $attributes, array $values) use ($connection, &$created): void {
        $system = GameSystem::on($connection ?? config('database.default'))->firstOrCreate($attributes, $values);

        if ($system->wasRecentlyCreated) {
            $created[] = $system->slug;
        }
    };

    foreach (DemoSeedCommand::BOARD_GAME_SLUGS as $slug => $meta) {
        $write(
            ['slug' => $slug],
            ['type' => 'boardgame', 'name' => ['en' => ucfirst((string) $slug)], 'min_players' => $meta['min'], 'max_players' => $meta['max'], 'average_play_time' => $meta['dur']],
        );
    }
    foreach (DemoSeedCommand::TTRPG_SLUGS as $slug => $meta) {
        $write(
            ['slug' => $slug],
            ['type' => 'ttrpg', 'name' => ['en' => ucfirst((string) $slug)], 'min_players' => $meta['min'], 'max_players' => $meta['max']],
        );
    }

    return $created;
}

/**
 * Convert an unsaved, factory-made model into a raw-insert row for bulk
 * seeding (M073/S02/T02): getAttributes() with BackedEnum values flattened
 * to their backing storage value and array/JSON-cast attributes encoded —
 * the exact column values Eloquent would have written from the same made
 * instance, minus everything model events do.
 *
 * Raw inserts skip Eloquent events, so the CALLER stamps what those events
 * would have stamped (MEM291): pass the id (HasPlatformUuid generation
 * never runs without a save) and any NOT NULL timestamp columns through
 * $extra, and mirror observer side effects the rows' readers actually
 * depend on (e.g. the participant observers' approved_at stamp on Approved
 * rows — GameParticipantObserver and CampaignParticipantObserver alike, so a
 * bulk-inserted Approved row reads as "never approved" by the agreement lock).
 * Rows whose model events matter to what is being asserted stay on
 * factory create() — bulk-insert only pure volume.
 *
 * Defined here (not per-file) so every Pest process sees it — the badge
 * sweep/rarity suites and the later bulk-seeding slices share it.
 *
 * @param  array<string, mixed>  $extra  extra columns stamped by the caller; on key collisions these win
 * @return array<string, mixed>
 */
function factoryInsertRow(Model $model, array $extra = []): array
{
    $row = [];

    foreach ($model->getAttributes() as $column => $value) {
        $row[$column] = match (true) {
            $value instanceof BackedEnum => $value->value,
            is_array($value) => json_encode($value),
            default => $value,
        };
    }

    return $extra + $row;
}

/**
 * Build the path to a test fixture file.
 */
function fixture_path(string $file): string
{
    return base_path("tests/Fixtures/{$file}");
}

/**
 * Create a user with a specific permission for game tests.
 */
function gameTestCreateUserWithPermission(string $permission = 'create game', bool $canCreatePublic = false): User
{
    seedPermissions();
    $user = User::factory()->create(['profile_complete' => true, 'can_create_public_entries' => $canCreatePublic]);

    // Game/Campaign creation now checks profile_complete, not the 'create game' permission.
    // Keep the permission grant for update/delete policy tests that still use it.
    if ($permission !== 'create game') {
        setPermissionsTeamId(1);
        $user->givePermissionTo($permission);
        $user->unsetRelations();
        setPermissionsTeamId(1);
    }

    return $user;
}

/**
 * Create a verified *commercial* venue with an explicit slug + address.
 *
 * LocationFactory::verifiedVenue() picks a random VenueType (which can include
 * Other), so the type is forced to a commercial type here. The slug is set
 * explicitly because Location has no auto-slug-on-save hook (unlike User) —
 * only the migration backfill / explicit assignment sets it.
 *
 * Defined here (not in a per-file test helper) so it is available in every
 * Pest process, including --parallel workers. VenueDetailTest and
 * VenueReviewsTest both call it; defining it in only one of those files broke
 * the other under --parallel (cross-file global function lookup is per-process).
 */
function createVerifiedVenue(array $overrides = [], ?City $city = null): Location
{
    // With a hub the venue joins it explicitly (D359): inCity() sets the
    // link and the hub's name and country as the venue's labels.
    $factory = $city === null
        ? Location::factory()->verifiedVenue()
        : Location::factory()->verifiedVenue()->inCity($city);

    return $factory->create(array_merge([
        'venue_type' => VenueType::Cafe,
        // Str::random (not uniqid) because the slug column is UNIQUE: uniqid()
        // is microtime-based with no entropy, so two parallel Pest workers
        // starting in the same microsecond can collide and trip a unique
        // violation. Str::random(8) gives real entropy for parallel safety.
        'slug' => 'test-venue-'.Str::random(8),
        'name' => 'Test Venue '.Str::random(8),
        'address' => '123 Test Street',
        'postal_code' => '10115',
        'city' => $city?->city ?? 'Berlin',
        'country' => $city?->country ?? 'DEU',
    ], $overrides));
}

/**
 * The registry row of one hub (D359): a canonical city — an OSM identity
 * and a centroid — that locations link to through locations.city_id.
 *
 * Saving a Location links nothing and writes no registry row (D366), so a
 * test that means a hub creates the row here and attaches its locations
 * with Location::factory()->inCity(). Nothing is looked up: a second call
 * for the same slug is a unique violation, not a silent reuse — two hubs
 * of one name are two rows with two slugs ('neustadt' and 'neustadt-u1x'),
 * and the test says so by naming each slug.
 *
 * The slug is the Str::slug of the name unless $overrides names one. Pass
 * the cluster's coordinates: CityFactory::canonical() derives the row's
 * geohash_4 and region_prefix from the centroid, so a hub pins its region
 * the way its locations do.
 *
 * Defined here (not in a per-file test helper) so it is available in every
 * Pest process, including --parallel workers (see createVerifiedVenue).
 *
 * @param  array<string, mixed>  $overrides
 */
function createHubCity(string $city, float $latitude, float $longitude, array $overrides = []): City
{
    return City::factory()->canonical(array_merge([
        'slug' => Str::slug($city),
        'city' => $city,
        'country' => 'DEU',
        'latitude' => $latitude,
        'longitude' => $longitude,
    ], $overrides))->create();
}

/**
 * An organizer who may create and manage events: profile complete, verified,
 * holding the 'create event' permission.
 *
 * Defined here (not in a per-file test helper) so every file that drives the
 * event forms — the form tests themselves, the listing's city filter and the
 * hub count (M086/S06-T03) — shares one shape, in every Pest process
 * including --parallel workers (see createVerifiedVenue).
 */
function eventTestOrganizer(): User
{
    seedPermissions();
    $user = User::factory()->create(['profile_complete' => true, 'email_verified_at' => now()]);

    setPermissionsTeamId(1);
    $user->givePermissionTo('create event');
    $user->unsetRelations();
    setPermissionsTeamId(1);

    return $user;
}

/**
 * Open a slot in a full game by rejecting one non-owner approved participant.
 */
function openSlot(Game $game): void
{
    $game->participants()
        ->where('status', ParticipantStatus::Approved->value)
        ->where('user_id', '!=', $game->owner_id)
        ->first()
        ->update(['status' => ParticipantStatus::Rejected->value]);
}

/**
 * Count a game's participants in a given status.
 *
 * Defined here (not in a per-file test helper) so it is available in every
 * Pest process, including --parallel workers. CapacityServiceTest and
 * CapacityGameDetailTest both call it; defining it in only one of those files
 * broke the other under --parallel (cross-file global function lookup is
 * per-process — same failure mode as createVerifiedVenue above).
 */
function countStatus(Game $game, ParticipantStatus $status): int
{
    return $game->participants()
        ->where('status', $status->value)
        ->count();
}

/**
 * Strip the metadata sidecar of a Livewire temporary upload a test picked on a
 * form, so every later read of that upload takes its PRODUCTION branch.
 *
 * `->set('<property>', <file>)` drives the real upload round trip, so the form
 * holds a real TemporaryUploadedFile on the temporary disk. The harness stores a
 * `<hash>.json` sidecar next to it, and TemporaryUploadedFile::getSize() and
 * ::getMimeType() answer from that sidecar only under runningUnitTests() — the
 * branch that hides a read of an upload AFTER it was stored. Stripping `size`
 * and `type` makes both reads hit the temporary file itself, exactly as in
 * production, where a stored upload is already gone.
 *
 * Defined here (not per-file) so every Pest process sees it, whichever suite
 * exercises a consumed upload.
 */
function stripTemporaryUploadMetadata(Testable $form, string $property = 'cover_image'): void
{
    $upload = $form->get($property);

    if (! $upload instanceof TemporaryUploadedFile) {
        throw new RuntimeException("Pick an upload on [{$property}] before stripping its metadata sidecar.");
    }

    $disk = FileUploadConfiguration::storage();
    $sidecar = FileUploadConfiguration::path($upload->getFilename().'.json');
    $meta = json_decode((string) $disk->get($sidecar), true);

    if (! is_array($meta) || ! isset($meta['size'], $meta['type'])) {
        throw new RuntimeException('The metadata sidecar of the picked upload was not found: the Livewire upload harness changed.');
    }

    $disk->put($sidecar, json_encode(Arr::except($meta, ['size', 'type'])));
}

/**
 * Whether a rendered form shows the input or select with the given id as
 * disabled. Read off the tag itself, so the attribute order of the markup is
 * not part of the assertion.
 */
function htmlFieldIsDisabled(string $html, string $id): bool
{
    return (bool) preg_match('/<(?:input|select)\b[^>]*\bid="'.preg_quote($id, '/').'"[^>]*\bdisabled/', $html);
}

/**
 * Whether a rendered <select> shows its option with the given value as disabled.
 * Only that select's own options are read, whatever else the page renders.
 */
function htmlSelectOptionIsDisabled(string $html, string $selectId, string $value): bool
{
    if (preg_match('/<select\b[^>]*\bid="'.preg_quote($selectId, '/').'"[^>]*>(.*?)<\/select>/s', $html, $select) !== 1) {
        return false;
    }

    return (bool) preg_match('/<option value="'.preg_quote($value, '/').'"[^>]*\bdisabled/', $select[1]);
}

// ── SEO Test Helpers ──────────────────────────────────────────────────────

/**
 * Assert that the response contains a <title> tag with the expected name.
 * Only asserts the name portion — does not couple to the title suffix format
 * (separator, site name), so title template changes don't break tests.
 */
function assertPageTitle(TestResponse $response, string $expectedName): void
{
    $content = $response->content();
    preg_match('/<title>(.*?)<\/title>/', $content, $matches);
    $actual = html_entity_decode($matches[1] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
    test()->assertStringContainsString($expectedName, $actual,
        "Expected page title to contain '{$expectedName}', got '{$actual}'");
}

/**
 * Assert that the response contains an OG meta tag with the expected property and content.
 * Verifies property and value are in the same <meta> element.
 */
function assertOgMetaTag(TestResponse $response, string $property, string $expectedContent): void
{
    $content = $response->content();
    // Match <meta property="og:xxx" content="yyy"> or <meta content="yyy" property="og:xxx">
    $pattern = '/<meta\s[^>]*property=["\']'.preg_quote($property, '/').'["\'][^>]*content=["\']([^"\']*)["\'][^>]*>/';
    if (! preg_match($pattern, $content, $matches)) {
        // Try reversed attribute order
        $pattern2 = '/<meta\s[^>]*content=["\']([^"\']*)["\'][^>]*property=["\']'.preg_quote($property, '/').'["\'][^>]*>/';
        preg_match($pattern2, $content, $matches);
    }
    $actual = $matches[1] ?? '';
    test()->assertStringContainsString($expectedContent, $actual,
        "Expected OG {$property} content to contain '{$expectedContent}', got '{$actual}'");
}

/**
 * Assert that the response contains an OG meta tag property (content value not checked).
 */
function assertOgMetaTagPresent(TestResponse $response, string $property): void
{
    $content = $response->content();
    test()->assertStringContainsString("property=\"{$property}\"", $content,
        "Expected to find meta tag with property=\"{$property}\"");
}

/**
 * Extract the content attribute from a <meta name="description" content="..."> tag.
 */
function extractMetaDescription(string $html): string
{
    // Handle both attribute orders: name before content and content before name
    preg_match('/<meta\s+name="description"\s+content="([^"]*)"/', $html, $matches)
        || preg_match('/<meta\s+content="([^"]*)"\s+name="description"/', $html, $matches);

    return html_entity_decode($matches[1] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/**
 * Extract all JSON-LD schemas from <script type="application/ld+json"> blocks.
 *
 * @return array<int, array>
 */
function extractJsonLdSchemas(string $html): array
{
    preg_match_all('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $matches);
    $schemas = [];
    foreach ($matches[1] as $json) {
        $decoded = json_decode($json, true);
        expect(json_last_error())->toBe(JSON_ERROR_NONE, 'JSON-LD parse error: '.json_last_error_msg());
        $schemas[] = $decoded;
    }

    return $schemas;
}

/**
 * Find a specific JSON-LD schema by @type from an array of schemas.
 */
function findSchemaByType(array $schemas, string $type): ?array
{
    foreach ($schemas as $schema) {
        // Handle both single @type and @type arrays (e.g., ["Product", "AggregateRating"])
        $types = $schema['@type'] ?? [];
        $types = is_array($types) ? $types : [$types];
        if (in_array($type, $types)) {
            return $schema;
        }
        // Also check inside @graph arrays
        if (isset($schema['@graph'])) {
            foreach ($schema['@graph'] as $node) {
                $nodeTypes = $node['@type'] ?? [];
                $nodeTypes = is_array($nodeTypes) ? $nodeTypes : [$nodeTypes];
                if (in_array($type, $nodeTypes)) {
                    return $node;
                }
            }
        }
    }

    return null;
}

/**
 * Serialize badge-fixture writes across parallel workers (2026-11-11).
 *
 * `pest --parallel` shares one testcontainer database. Badge tests on
 * sibling workers concurrently write the SAME badge_definitions rows —
 * badges:sync upserts (BadgeServiceTest et al.) and factory creates
 * pinned to real registry keys ('debut', 'campaign_compleat', …) — and
 * two uncommitted transactions inserting overlapping unique keys in
 * different orders deadlock on badge_definitions_key_unique
 * (SQLSTATE[40P01], observed twice in full-gate runs 2026-11-11). The
 * transaction-scoped advisory lock makes every test that takes it run
 * one-at-a-time across workers; it releases automatically when the
 * test's transaction rolls back. Called from the beforeEach of every
 * badge-fixture file (tests/Feature/Badges/* plus the four files
 * outside it that create badge definitions).
 */
function serializeBadgeDefinitionWrites(): void
{
    takeRegistryLock(1651365401);
}

/**
 * Take one of the registry locks, standing in line on the queue's own clock.
 *
 * These locks are the suite's queue: a waiter stands behind whichever tests
 * hold the lock, and on CI's runners the longest of them — the demo seeder's
 * badge sweep, which takes both — runs for several minutes. The role's bound
 * (tests/bootstrap.php, five minutes) is for waits nobody intends, and must
 * not cut this queue short: under it, nightly run 48147653374 (2026-12-08)
 * cancelled two waiters, DemoSeedCommandTest and DemoSeedContentTest, behind
 * that holder. So the wait for the lock gets thirty minutes — three times
 * that holder — and only the wait: the setting is transaction-local and is
 * reset as soon as the lock is the test's. A wait that outlasts the thirty
 * minutes still fails, naming the waiter.
 *
 * set_config() rather than SET, because only the function form takes its
 * value as a parameter; its third argument is SET LOCAL's "until the
 * transaction ends". Nothing is reset after a failed wait: the cancelled
 * statement has aborted the transaction, which the test's own rollback then
 * ends — and takes the setting with it.
 */
function takeRegistryLock(int $key): void
{
    DB::statement("SELECT set_config('lock_timeout', ?, true)", [registryLockWait()]);
    DB::statement('SELECT pg_advisory_xact_lock(?)', [$key]);
    DB::statement('SET LOCAL lock_timeout = DEFAULT');
}

/**
 * How long a test stands in line for a registry lock.
 *
 * TEST_REGISTRY_LOCK_WAIT replaces it for a run; nothing in the suite sets
 * it, and TestSessionLockTimeoutTest shortens it to prove which clock the
 * wait runs on.
 */
function registryLockWait(): string
{
    $wait = getenv('TEST_REGISTRY_LOCK_WAIT');

    return is_string($wait) && $wait !== '' ? $wait : '30min';
}

/**
 * Serialize hub-fixture writes across parallel workers (2026-11-30).
 *
 * serializeBadgeDefinitionWrites(), for the city registry. A Postgres
 * unique-index INSERT waits for any UNCOMMITTED transaction that inserted
 * the same key, so on the one shared parallel database two workers that
 * each hold one fixed key and then ask for the other's deadlock
 * (SQLSTATE[40P01] on cities_slug_unique, 3 of 3 slice-closeout runs:
 * RebuildCanonicalCityHubsTest inserted hamburg before berlin while
 * RecomputeCityHubsTest inserted berlin before hamburg).
 *
 * A cycle needs a test that WAITS while it HOLDS a key, so only tests that
 * write two or more fixed registry keys take the lock:
 *   - two rows or cells with fixed keys (cities.slug, city_cells.geohash),
 *     in any order — the order is not something to rely on, it changes
 *     with the next fixture edit;
 *   - a fixed OSM triple plus any other fixed key;
 *   - ONE row carrying both a fixed slug and a fixed OSM id — a single
 *     INSERT holds the slug while it waits on the triple.
 * A test that writes one fixed key can make another wait briefly, but never
 * waits while holding anything, so it is safe without the lock. Called
 * from the beforeEach of every file with such a test — add the call when a
 * new test creates two hubs, two cells, or a row with a pinned OSM id.
 *
 * A different key from the badge lock, so the two fixture families never
 * wait on each other. A file that needs both calls them in the order they
 * are defined here (badges, then cities): two locks taken in opposite
 * orders deadlock.
 *
 * How long a waiter waits: the queue's own clock (takeRegistryLock), not the
 * five minutes tests/bootstrap.php gives every session for the waits nobody
 * intends. A lock held by a test that never ends still fails the waiters —
 * naming them — instead of stopping the suite.
 */
function serializeCityRegistryWrites(): void
{
    takeRegistryLock(1651365402);
}
