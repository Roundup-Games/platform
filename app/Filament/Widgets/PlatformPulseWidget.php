<?php

namespace App\Filament\Widgets;

use App\Enums\CampaignStatus;
use App\Enums\Visibility;
use App\Filament\Resources\TicketResource;
use App\Models\Campaign;
use App\Models\City;
use App\Models\Event;
use App\Models\Game;
use App\Models\GameSystem;
use App\Models\Location;
use Escalated\Laravel\Models\Ticket;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Cache;

/**
 * Platform pulse (replaces the framework-version widget): what the
 * platform actually IS right now — what is on, the support queue, the
 * catalog, and the city-hub triage queue.
 *
 * Every figure is the rule of the surface it describes, not a private
 * copy of it: sessions are what the public pages count (the model's
 * public, scheduled and upcoming scopes), and open tickets are what the
 * ticket queue and its sidebar badge count — the ticket model's own scope,
 * which leaves out deleted tickets and shows an agent only the departments
 * that are theirs. A raw table query here once read 56 open tickets on a
 * queue holding 0: soft-deleted rows whose status had stayed "open"
 * (2026-12-22).
 *
 * Counts cache for 5 minutes: every figure is a table aggregate, and the
 * card re-polls — no reason to scan per render. The queue is cached per
 * viewer, and more briefly: it is the one figure that differs between
 * viewers, and the one that changes as they work.
 *
 * Visible to everyone who reaches the panel. A support agent works the
 * queue from here; the operational cards are admins' (QueueHealthWidget).
 */
class PlatformPulseWidget extends StatsOverviewWidget
{
    protected ?string $heading = 'Platform Pulse';

    protected static ?int $sort = -4;

    /** Filament polls a stat widget every 5 seconds unless told otherwise; the figures are cached for a minute to five. */
    protected ?string $pollingInterval = '60s';

    /** The queue's colour follows the ticket sidebar's own thresholds. */
    private const int QUEUE_BUSY = 10;

    protected function getStats(): array
    {
        $stats = Cache::remember('admin:platform-pulse', now()->addMinutes(5), fn (): array => [
            'sessions' => Game::query()->public()->scheduled()->upcoming()->count(),
            'campaigns' => Campaign::query()
                ->where('status', CampaignStatus::Active->value)
                ->where('visibility', Visibility::Public->value)
                ->count(),
            'events' => Event::query()->where('is_public', true)->where('start_date', '>=', community_now()->toDateString())->count(),
            'systems' => GameSystem::query()->count(),
            'venues' => Location::query()->where('is_verified', true)->count(),
            'hub_queue' => City::query()->where('curation_state', 'discovered')->count(),
            'hubs_curated' => City::query()->where('curation_state', 'curated')->count(),
        ]);

        $openTickets = Cache::remember(
            'admin:platform-pulse:tickets:'.(auth()->id() ?? 'nobody'),
            now()->addMinute(),
            fn (): int => Ticket::query()->open()->count(),
        );

        return [
            Stat::make('Upcoming public sessions', $stats['sessions'])
                ->description($stats['events'].' upcoming public events · '.$stats['campaigns'].' active public campaigns'),
            Stat::make('Open tickets', $openTickets)
                ->description('support queue · not resolved or closed')
                ->color(match (true) {
                    $openTickets > self::QUEUE_BUSY => 'danger',
                    $openTickets > 0 => 'warning',
                    default => 'success',
                })
                ->url(TicketResource::getUrl('index')),
            Stat::make('City hub triage', $stats['hub_queue'].' discovered')
                ->description($stats['hubs_curated'].' curated · auto-discovered hubs awaiting review')
                ->color($stats['hub_queue'] > 0 ? 'warning' : 'success'),
            Stat::make('Catalog', number_format((float) $stats['systems']).' systems')
                ->description($stats['venues'].' verified venues'),
        ];
    }
}
