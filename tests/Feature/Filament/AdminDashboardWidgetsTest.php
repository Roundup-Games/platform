<?php

use App\Filament\Widgets\DatabaseHealthWidget;
use App\Filament\Widgets\PlatformPulseWidget;
use App\Filament\Widgets\QueueHealthWidget;
use App\Filament\Widgets\RedisHealthWidget;
use App\Filament\Widgets\UserStatsWidget;
use App\Models\User;
use App\Support\CacheMetrics;
use App\Support\DatabaseBloat;
use Illuminate\Support\Facades\Redis;

use function Pest\Laravel\actingAs;

//
// The dashboard's health cards — PostgreSQL and Redis — and what every
// dashboard card shares: who sees it, how often it re-polls, and what it
// says about itself. Smoke-rendered as a Platform Admin, with the figures a
// test database cannot supply given by stubs.
//
// The sizes below are the ones production showed on 2026-12-22.
//

beforeEach(function () {
    seedRoles();

    $this->platformAdmin = User::factory()->create();
    $this->platformAdmin->assignRole('Platform Admin');
    actingAs($this->platformAdmin);
    Filament\Facades\Filament::setCurrentPanel('admin');
    Cache::flush();

    /** A bloat report from fixture tables, in place of the test database's. */
    $this->bloatFrom = function (array $tables, ?int $databaseBytes = 883 * 1048576): void {
        app()->instance(DatabaseBloat::class, new class($tables, $databaseBytes) extends DatabaseBloat
        {
            /** @param list<array{name: string, rows: int, bytes: int, row_width: int, indexes: int}> $tables */
            public function __construct(private readonly array $tables, private readonly ?int $databaseBytes) {}

            protected function tables(): array
            {
                return $this->tables;
            }

            protected function databaseBytes(): ?int
            {
                return $this->databaseBytes;
            }
        });
    };

    /** @return array{name: string, rows: int, bytes: int, row_width: int, indexes: int} */
    $this->table = fn (string $name, int $rows, int $megaBytes, int $rowWidth = 100, int $indexes = 4): array => [
        'name' => $name,
        'rows' => $rows,
        'bytes' => $megaBytes * 1048576,
        'row_width' => $rowWidth,
        'indexes' => $indexes,
    ];
});

it('measures bloat in space the rows do not need, not in a dead-tuple count', function () {
    // The old card flagged scheduled_task_runs "autovacuum behind" (54 MB
    // of live rows, a 12% churn that is due for vacuum at ~31,000 dead) and
    // could not see the tables that are almost entirely dead.
    ($this->bloatFrom)([
        ($this->table)('user_relationships', 7, 350, 71, 4),
        ($this->table)('failed_jobs', 4, 190, 1174, 2),
        ($this->table)('scheduled_task_runs', 154_000, 54, 130, 3),
    ]);

    $stat = dashboardStat(DatabaseHealthWidget::class, 'Bloat watch');

    expect($stat['value'])->toBe('540 MB in 2 tables')
        ->and($stat['description'])->toContain('61% of the database is dead space')
        ->and($stat['description'])->toContain('user_relationships 350 MB')
        ->and($stat['description'])->toContain('failed_jobs 190 MB')
        ->and($stat['description'])->not->toContain('scheduled_task_runs')
        ->and($stat['description'])->not->toContain('autovacuum behind')
        ->and($stat['color'])->toBe('warning');
});

it('names one bloated table in the singular', function () {
    ($this->bloatFrom)([
        ($this->table)('failed_jobs', 4, 190, 1174, 2),
    ]);

    expect(dashboardStat(DatabaseHealthWidget::class, 'Bloat watch')['value'])->toBe('190 MB in 1 table');
});

it('counts the bloated tables it cannot name', function () {
    ($this->bloatFrom)([
        ($this->table)('user_relationships', 7, 350, 71, 4),
        ($this->table)('failed_jobs', 4, 190, 1174, 2),
        ($this->table)('game_participants', 21, 98, 191, 5),
        ($this->table)('users', 9, 29, 577, 7),
    ]);

    $stat = dashboardStat(DatabaseHealthWidget::class, 'Bloat watch');

    expect($stat['value'])->toBe('667 MB in 4 tables')
        ->and($stat['description'])->toContain('user_relationships 350 MB, failed_jobs 190 MB, game_participants 98 MB, +1 more');
});

it('calls the database clean while no table holds much more space than its rows need', function () {
    ($this->bloatFrom)([
        ($this->table)('scheduled_task_runs', 154_000, 54, 130, 3),
        ($this->table)('game_systems', 2310, 13, 1970, 9),
    ]);

    $stat = dashboardStat(DatabaseHealthWidget::class, 'Bloat watch');

    expect($stat['value'])->toBe('clean')
        ->and($stat['description'])->toBe('no table holds much more space than its rows need')
        ->and($stat['color'])->toBe('success');
});

it('gives the database size with its uptime as a duration, and nothing that tells an operator nothing', function () {
    $stat = dashboardStat(DatabaseHealthWidget::class, 'Size');

    expect($stat['description'])->toMatch('/^\d+ connections · up .+$/')
        ->and($stat['description'])->not->toContain('ago')
        ->and($stat['description'])->not->toContain('migrations');
});

it('renders the app cache ratio without judging it on thresholds that have no basis', function () {
    // 64% was red ("danger") on a small site where most lookups are a
    // first visitor after an expiry. The ratio is a fact; it is not a fault.
    $connection = Mockery::mock();
    $connection->shouldReceive('get')->with(CacheMetrics::HITS_KEY)->andReturn(640);
    $connection->shouldReceive('get')->with(CacheMetrics::MISSES_KEY)->andReturn(360);
    Redis::shouldReceive('connection')->with('cache')->andReturn($connection);
    Redis::shouldReceive('info')->andReturn([
        'Memory' => ['used_memory_human' => '3.92M'],
        'Server' => ['uptime_in_days' => '1'],
        'Clients' => ['connected_clients' => '20'],
    ]);
    Redis::shouldReceive('dbSize')->andReturn(244);

    $stats = dashboardStats(RedisHealthWidget::class);

    expect(array_column($stats, 'label'))->toBe(['App cache hit ratio', 'Keys', 'Memory'])
        ->and($stats[0]['value'])->toBe('64.0%')
        ->and($stats[0]['color'])->toBeNull()
        ->and($stats[0]['description'])->toContain('640 hits · 360 misses')
        ->and($stats[1]['value'])->toBe('244')
        ->and($stats[2]['value'])->toBe('3.92M');
});

it('renders redis health and fails soft when redis is unreachable', function () {
    // Force the outage branch deterministically — a dev machine with a
    // local Redis running would otherwise take the healthy path and break
    // this test (exactly what happened on this workstation).
    Redis::shouldReceive('info')->andThrow(new RuntimeException('connection refused'));

    Livewire\Livewire::test(RedisHealthWidget::class)
        ->assertOk()
        ->assertSee('unreachable')
        // An operator cannot look up a note from a dashboard card.
        ->assertDontSee('MEM1147');
});

it('re-polls no faster than its figures change', function () {
    // Filament polls a stat widget every 5 seconds unless told otherwise;
    // these cards serve figures cached for 90 seconds to 5 minutes.
    foreach ([PlatformPulseWidget::class, DatabaseHealthWidget::class, RedisHealthWidget::class, UserStatsWidget::class] as $widget) {
        expect((new ReflectionClass($widget))->getDefaultProperties()['pollingInterval'])->toBe('60s');
    }
});

it('keeps the operational cards to admins, and the pulse for everyone who reaches the panel', function () {
    foreach ([PlatformPulseWidget::class, QueueHealthWidget::class, DatabaseHealthWidget::class, RedisHealthWidget::class, UserStatsWidget::class] as $widget) {
        expect($widget::canView())->toBeTrue();
    }

    // A support agent works the queue; PostgreSQL, Redis and user figures
    // are not theirs to read.
    $agent = User::factory()->create();
    $agent->assignRole('Service Admin');
    actingAs($agent);

    foreach ([DatabaseHealthWidget::class, RedisHealthWidget::class, UserStatsWidget::class] as $widget) {
        expect($widget::canView())->toBeFalse();
    }

    expect(PlatformPulseWidget::class::canView())->toBeTrue();
});

it('renders the dashboard itself for an admin and for an agent', function () {
    // Cards load lazily, after the page; what the page owes both roles is
    // an answer that is not a refusal. Each card's own rule is pinned above.
    $this->get('/admin')->assertOk();

    $agent = User::factory()->create();
    $agent->assignRole('Service Admin');
    actingAs($agent);

    $this->get('/admin')->assertOk();
});

it('no longer ships the framework-version system info widget', function () {
    expect(file_exists(app_path('Filament/Widgets/SystemInfoWidget.php')))->toBeFalse();
});
