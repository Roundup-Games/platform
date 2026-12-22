<?php

namespace App\Filament\Widgets;

use App\Models\User;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Cache;

/**
 * User statistics: how many accounts, how they grow, how far they get.
 *
 * An anonymized row is a deleted account kept for what refers to it, so no
 * figure here counts it.
 *
 * No tile is coloured. A share of completed profiles or verified addresses
 * is a fact about the funnel; green above a threshold nobody derived said
 * "fine" about things that have no "wrong".
 *
 * Admins only — user figures are not a support agent's to read. The same
 * rule as QueueHealthWidget: panel admission alone must not surface it.
 */
class UserStatsWidget extends StatsOverviewWidget
{
    protected ?string $heading = 'User Statistics';

    protected static ?int $sort = 0;

    /** Filament polls a stat widget every 5 seconds unless told otherwise; these figures are cached for 5 minutes. */
    protected ?string $pollingInterval = '60s';

    public static function canView(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    protected function getStats(): array
    {
        // Seven aggregate scans of the users table per refresh — cache 5 min.
        $s = Cache::remember('admin:user-stats', now()->addMinutes(5), function (): array {
            $accounts = User::query()->notAnonymized();
            $now = now();
            $joined = fn (int $days): int => (clone $accounts)->where('created_at', '>=', $now->copy()->subDays($days))->count();
            $verified = fn (int $days): int => (clone $accounts)->whereNotNull('email_verified_at')->where('email_verified_at', '>=', $now->copy()->subDays($days))->count();

            return [
                'total' => (clone $accounts)->count(),
                'new_7d' => $joined(7),
                'new_30d' => $joined(30),
                'profile_complete' => (clone $accounts)->where('profile_complete', true)->count(),
                'verified' => (clone $accounts)->whereNotNull('email_verified_at')->count(),
                'verified_7d' => $verified(7),
                'verified_30d' => $verified(30),
            ];
        });

        $total = $s['total'];
        $share = fn (int $count): string => ($total > 0 ? (int) round($count / $total * 100) : 0).'% of all users';

        return [
            Stat::make('Total Users', number_format($total))
                ->description($s['new_7d'].' joined in the last 7 days · '.$s['new_30d'].' in the last 30 days'),
            Stat::make('Profile Complete', number_format($s['profile_complete']))
                ->description($share($s['profile_complete'])),
            Stat::make('Email Verified', number_format($s['verified']))
                ->description($share($s['verified'])),
            Stat::make('Email verifications (30d)', number_format($s['verified_30d']))
                ->description($s['verified_7d'].' of them in the last 7 days'),
        ];
    }
}
