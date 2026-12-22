<?php

namespace App\Filament\Widgets;

use App\Support\CacheMetrics;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;

/**
 * Redis: the app's own cache effectiveness, and the server's size.
 *
 * The ratio is app-scoped (CacheMetrics: roundup cache keys only). Redis's
 * server-wide keyspace counters are not shown at all — on this shared
 * instance they are dominated by queue-worker sentinel misses and other
 * tenants, so they read as a failing cache whatever the app does.
 *
 * The ratio carries no colour. On a small site most lookups are a first
 * visitor after an expiry, so it sits far below any textbook figure without
 * anything being wrong; red on a number nobody can act on only teaches
 * people to ignore red.
 *
 * Admins only — an operator's card, not a support agent's. The same rule
 * as QueueHealthWidget: panel admission alone must not surface it.
 */
class RedisHealthWidget extends StatsOverviewWidget
{
    protected ?string $heading = 'Redis';

    protected static ?int $sort = -1;

    /** Filament polls a stat widget every 5 seconds unless told otherwise; these figures are cached for 90 seconds. */
    protected ?string $pollingInterval = '60s';

    public static function canView(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    protected function getStats(): array
    {
        try {
            /** @var array{memory: string, clients: int, uptime_days: int, keys: int} $s */
            $s = Cache::remember('admin:redis-health', now()->addSeconds(90), function (): array {
                $info = Redis::info('memory', 'server', 'clients');

                // predis nests INFO by section ('Stats' => [...]); flatten
                // both shapes so the lookups below always see scalar keys.
                $i = [];
                foreach ((array) $info as $section) {
                    if (is_array($section)) {
                        $i = array_merge($i, $section);
                    }
                }
                $str = fn (string $k, string $d = '0'): string => is_string($i[$k] ?? null) || is_int($i[$k] ?? null) ? (string) $i[$k] : $d;

                return [
                    'memory' => $str('used_memory_human', 'n/a'),
                    'clients' => (int) $str('connected_clients'),
                    'uptime_days' => (int) $str('uptime_in_days'),
                    'keys' => (int) Redis::dbSize(),
                ];
            });
        } catch (\Throwable) {
            return [
                Stat::make('Redis', 'unreachable')
                    ->description('connection failed — check the Redis container and its network')
                    ->color('danger'),
            ];
        }

        $app = CacheMetrics::snapshot();
        $appRatio = $app['ratio'];

        return [
            Stat::make('App cache hit ratio', $appRatio === null ? 'n/a (no app traffic yet)' : number_format($appRatio, 1).'%')
                ->description(number_format($app['hits']).' hits · '.number_format($app['misses']).' misses — roundup cache keys only'),
            Stat::make('Keys', number_format($s['keys']))
                ->description($s['clients'].' connected clients · up '.$s['uptime_days'].'d'),
            Stat::make('Memory', $s['memory'])
                ->description(config('queue.default') === 'redis' ? 'cache + queue + horizon' : 'cache'),
        ];
    }
}
