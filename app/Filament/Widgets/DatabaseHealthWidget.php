<?php

namespace App\Filament\Widgets;

use App\Support\DatabaseBloat;
use Carbon\Carbon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * PostgreSQL health: the numbers that matter operationally — buffer cache
 * hit ratio (is the working set served from RAM), dead space (the recurring
 * issue on this deployment: bulk deletes leave tables tens or hundreds of
 * MB larger than their rows, and nothing vacuums them), and size with
 * uptime.
 *
 * Dead space is measured in bytes, through DatabaseBloat, because the
 * dead-tuple counter the card used to show called healthy churn bloat and
 * could not see the tables that were almost entirely dead.
 *
 * Admins only — an operator's card, not a support agent's. The same rule
 * as QueueHealthWidget: panel admission alone must not surface it.
 */
class DatabaseHealthWidget extends StatsOverviewWidget
{
    protected ?string $heading = 'PostgreSQL';

    protected static ?int $sort = -2;

    /** Filament polls a stat widget every 5 seconds unless told otherwise; these figures are cached for 2 minutes. */
    protected ?string $pollingInterval = '60s';

    /** Bloated tables named in the tile; the rest are counted. */
    private const int TABLES_NAMED = 3;

    public static function canView(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    /**
     * @return array{size: string, uptime: string, hit: int, read: int, connections: int, bloat: array{tables: list<array{name: string, waste: int}>, total_bytes: int, database_bytes: int|null}}
     */
    private function collect(): array
    {
        $sizeRow = DB::selectOne('select pg_size_pretty(pg_database_size(current_database())) as size, pg_postmaster_start_time() as t');

        $ioRow = DB::selectOne('
            select coalesce(sum(heap_blks_hit), 0) as hit, coalesce(sum(heap_blks_read), 0) as read
            from pg_statio_user_tables');

        $size = $sizeRow instanceof stdClass && is_string($sizeRow->size ?? null) ? $sizeRow->size : 'n/a';
        $startedAt = $sizeRow instanceof stdClass && is_string($sizeRow->t ?? null) ? Carbon::parse($sizeRow->t) : null;

        $hit = 0;
        $read = 0;
        if ($ioRow instanceof stdClass) {
            $hit = is_numeric($ioRow->hit) ? (int) $ioRow->hit : 0;
            $read = is_numeric($ioRow->read) ? (int) $ioRow->read : 0;
        }

        $connections = DB::scalar('select count(*) from pg_stat_activity where datname = current_database()');

        return [
            'size' => $size,
            // A duration, not a moment: diffForHumans() would say "1 day ago".
            'uptime' => $startedAt?->diff(now())->forHumans(['parts' => 2, 'join' => ' ']) ?? 'n/a',
            'hit' => $hit,
            'read' => $read,
            'connections' => is_numeric($connections) ? (int) $connections : 0,
            'bloat' => app(DatabaseBloat::class)->report(),
        ];
    }

    /**
     * @return array<int, Stat>
     */
    protected function getStats(): array
    {
        try {
            /** @var array{size: string, uptime: string, hit: int, read: int, connections: int, bloat: array{tables: list<array{name: string, waste: int}>, total_bytes: int, database_bytes: int|null}} $s */
            $s = Cache::remember('admin:database-health', now()->addMinutes(2), fn (): array => $this->collect());
        } catch (\Throwable) {
            return [
                Stat::make('PostgreSQL', 'unreachable')
                    ->description('connection failed — check the postgresql17 container and its network')
                    ->color('danger'),
            ];
        }

        $total = $s['hit'] + $s['read'];
        $ratio = $total > 0 ? round($s['hit'] / $total * 100, 1) : null;

        $bloat = $s['bloat'];
        $tables = $bloat['tables'];
        $count = count($tables);
        $unnamed = $count - self::TABLES_NAMED;

        $share = $bloat['database_bytes'] !== null && $bloat['database_bytes'] > 0
            ? (int) round($bloat['total_bytes'] / $bloat['database_bytes'] * 100)
            : null;

        return [
            Stat::make('Buffer cache hit ratio', $ratio === null ? 'n/a' : $ratio.'%')
                ->description(number_format($s['hit']).' heap hits · '.number_format($s['read']).' disk reads since stats reset')
                ->color($ratio === null ? 'gray' : ($ratio >= 99 ? 'success' : ($ratio >= 95 ? 'warning' : 'danger'))),
            Stat::make('Size', $s['size'])
                ->description($s['connections'].' connections · up '.$s['uptime']),
            Stat::make('Bloat watch', $count === 0 ? 'clean' : self::bytes($bloat['total_bytes']).' in '.$count.' table'.($count === 1 ? '' : 's'))
                ->description($count === 0
                    ? 'no table holds much more space than its rows need'
                    : implode('', [
                        $share === null ? '' : $share.'% of the database is dead space: ',
                        implode(', ', array_map(
                            fn (array $table): string => $table['name'].' '.self::bytes($table['waste']),
                            array_slice($tables, 0, self::TABLES_NAMED),
                        )),
                        $unnamed > 0 ? sprintf(', +%d more', $unnamed) : '',
                        ' — a vacuum has not reclaimed it',
                    ]))
                ->color($count === 0 ? 'success' : 'warning'),
        ];
    }

    /**
     * A byte count the way pg_size_pretty writes it: 1024 to a unit, and no
     * decimal from 10 up.
     */
    private static function bytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $value = (float) $bytes;
        $unit = 0;

        while ($value >= 1024 && $unit < count($units) - 1) {
            $value /= 1024;
            $unit++;
        }

        return ($unit === 0 || $value >= 10 ? (string) (int) round($value) : number_format($value, 1)).' '.$units[$unit];
    }
}
