<?php

use App\Jobs\ComputePlatformScores;
use App\Models\GameSystem;
use App\Services\BggSeedService;
use App\Services\BggSyncService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Symfony\Component\Console\Input\InputOption;

Artisan::command('bgg:sync', function () {
    $ids = collect(explode(',', $this->option('ids') ?? ''))
        ->map(fn ($id) => trim($id))
        ->filter()
        ->map(fn ($id) => (int) $id)
        ->unique()
        ->values()
        ->toArray();

    if (empty($ids)) {
        $this->error('No BGG IDs provided. Use --ids=174430,25613');

        return 1;
    }

    $this->info('Syncing '.count($ids).' game(s) from BGG...');

    $service = app(BggSyncService::class);
    $result = $service->syncGameSystems($ids);

    $this->info("Synced: {$result->synced}, Failed: {$result->failed}");

    if (! empty($result->errors)) {
        foreach ($result->errors as $error) {
            $this->warn("- {$error}");
        }

        return 1;
    }

    return 0;
})->purpose('Sync game systems from BoardGameGeek by BGG ID')
    ->addOption('ids', null, InputOption::VALUE_REQUIRED, 'Comma-delimited BGG IDs');

Artisan::command('bgg:seed-top500', function () {
    $this->info('Seeding top 500 BGG games...');

    $seedService = app(BggSeedService::class);

    $result = $seedService->seedTop500(function (string $message) {
        $this->line("  {$message}");
    });

    $this->newLine();
    $this->info('Seed complete:');
    $this->line("  Base games: {$result['base_synced']} synced, {$result['base_failed']} failed");
    $this->line("  Expansions discovered: {$result['total_expansions_discovered']}");
    $this->line("  Expansions synced: {$result['expansions_synced']}, failed: {$result['expansions_failed']}");
    $this->line('  Total: '.($result['base_synced'] + $result['expansions_synced']).' game systems');

    return ($result['base_failed'] + $result['expansions_failed']) > 0 ? 1 : 0;
})->purpose('Seed database with top 500 BGG games and their expansions');

Artisan::command('bgg:weekly-sync', function () {
    $ids = GameSystem::whereNotNull('bgg_id')->pluck('bgg_id');

    if ($ids->isEmpty()) {
        $this->info('No game systems to sync.');

        return 0;
    }

    $this->info('Weekly sync: syncing '.count($ids).' game system(s) from BGG...');

    try {
        $service = app(BggSyncService::class);
        $result = $service->syncGameSystems($ids->toArray());

        $this->info("Synced: {$result->synced}, Failed: {$result->failed}");

        if (! empty($result->errors)) {
            foreach ($result->errors as $error) {
                $this->warn("- {$error}");
            }
        }

        return $result->failed > 0 ? 1 : 0;
    } catch (Throwable $e) {
        $this->error("Weekly sync failed: {$e->getMessage()}");

        return 1;
    }
})->purpose('Run weekly BGG sync for all existing game systems');

Artisan::command('platform-scores:compute', function () {
    ComputePlatformScores::dispatch();

    $this->info('ComputePlatformScores job dispatched to the queue.');
})->purpose('Compute platform popularity scores for all game systems');

// Foreground scheduler runs would starve every later entry in the 03:00
// window for hours while BGG throttles; background + single-server + overlap
// guard matches every other long-running entry in this file.
Schedule::command('bgg:weekly-sync')
    ->weekly()->mondays()->at('03:00')
    ->runInBackground()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('platform-scores:compute')->dailyAt('03:00')->onOneServer();

Schedule::command('discovery:sweep-active --window=60')
    ->everyTenMinutes()
    ->withoutOverlapping(10)
    ->onOneServer();

// City hubs — re-warm summary caches + curated-city snapshot columns, keep the cities sitemap fresh
Schedule::command('cityhubs:recompute')->hourly()->onOneServer();

// Core Web Vitals across representative templates (PSI API, free quota —
// 12 calls per run). Weekly cadence matches how slowly CWV actually moves;
// run on demand with `php artisan cwv:check` after performance work.
Schedule::command('cwv:check')
    ->weekly()->mondays()->at('05:00')
    ->runInBackground()
    ->withoutOverlapping()
    ->onOneServer();

// Google Search Console digest snapshot (rolling 28 days) for the Search
// Performance admin page. 06:00 so the day's data has settled; weekly.
Schedule::command('seo:gsc-digest')
    ->weekly()->mondays()->at('06:00')
    ->runInBackground()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('pwa:send-session-reminders')
    ->everyFiveMinutes()
    ->withoutOverlapping(10)
    ->onOneServer();

Schedule::command('waitlist:sweep-expired-confirmations')
    ->everyFiveMinutes()
    ->withoutOverlapping(10)
    ->onOneServer();

Schedule::command('attendance:resolve')
    ->everyThirtyMinutes()
    ->withoutOverlapping(10)
    ->onOneServer();

Schedule::command('attendance:auto-complete')
    ->everyThirtyMinutes()
    ->withoutOverlapping(10)
    ->onOneServer();

Schedule::command('attendance:nudge')
    ->everyThirtyMinutes()
    ->withoutOverlapping(10)
    ->onOneServer();

// Prune stale PWA data
Schedule::command('pwa:prune-stale-subscriptions')->weekly()->sundays()->at('03:00')->onOneServer();
Schedule::command('pwa:prune-visits')->monthly()->onOneServer();

// Weekly notification digest — one summary email per user instead of
// dozens of per-category emails. Monday 04:00 to avoid the Sunday maintenance window.
Schedule::command('notifications:weekly-digest')->weekly()->mondays()->at('04:00')->withoutOverlapping(10)->onOneServer();

// Burst-window flush sweep (D296, M082/S01): the durable second flush path
// for notification batches. The fast path is the 5-minute delayed
// FlushNotificationBatch job, but redis is ephemeral — a lost scheduled job
// would strand the buffered events, so the sweep re-dispatches the same job
// every minute (Knock's dual-path pattern; processed_at idempotency makes
// the double dispatch harmless). Sweep redispatches are bounded by the
// command's flush_attempts < 5 guard.
Schedule::command('notifications:flush-batches')->everyMinute()->onOneServer();

// Discord calendar digest — one edited message per guild rewritten daily, listing
// the next two weeks of public events. Daily 06:00 (morning check-in window);
// onOneServer prevents duplicate dispatches when multiple schedulers run.
Schedule::command('discord:publish-digest')->dailyAt('06:00')->onOneServer();

// Badges — nightly sweep over every registered evaluator (support-tenure
// tier crossings, attendance-streak recomputes, quiet lapses, backfills),
// prepending badges:sync so registry deploys converge (D186). 06:30 clears
// the crowded 02:00–06:00 maintenance window (discord digest is 06:00);
// observable via scheduled_task_runs (M068) + badges.sweep.* logs.
Schedule::command('badges:sweep')
    ->dailyAt('06:30')
    ->runInBackground()
    ->withoutOverlapping()
    ->onOneServer();

// Badges — rarity recompute (D195): holders/eligible counts + rarity tier
// on every badge_definitions row, the deferred second half of the nightly
// badge jobs beside its consumer (the gallery rarity display). 06:45 sits
// 15 min after badges:sweep so counts reflect that night's awards/lapses;
// no sync prepend (the 06:30 sweep already synced). Counts columns are
// job-owned — badges:sync never touches them. Observable via
// scheduled_task_runs + badges.rarity.* logs.
Schedule::command('badges:rarity')
    ->dailyAt('06:45')
    ->runInBackground()
    ->withoutOverlapping()
    ->onOneServer();

// Local-subscription expiry (fixed-period comps): 03:15 so the 06:30 badges:sweep
// lapses the Supporting Member badge the same night the membership ended.
// Observability is free via RecordScheduledTaskRun -> scheduled_task_runs + the
// Filament Scheduled Tasks page. Bounded single query pass, but unlike
// model:prune it dispatches MembershipEnded events — an overlapping run
// (manual + scheduled) would re-dispatch them — so it carries the same
// withoutOverlapping mutex as the badge jobs.
Schedule::command('subscriptions:expire')->dailyAt('03:15')->onOneServer()->withoutOverlapping(10);

// Escalated helpdesk — auto-escalation, SLA enforcement, ticket lifecycle
Schedule::command('escalated:evaluate-escalations')->everyFiveMinutes()->onOneServer();
Schedule::command('escalated:run-automations')->everyMinute()->onOneServer();
Schedule::command('escalated:wake-snoozed-tickets')->everyFiveMinutes()->onOneServer();
Schedule::command('escalated:close-resolved')->dailyAt('02:00')->onOneServer();
Schedule::command('escalated:purge-activities')->dailyAt('03:30')->onOneServer();
// Empties the trash: a ticket is deleted for good 30 days after it was put
// there. It also purges closed tickets, attachments and audit logs, but only
// once an admin sets a retention period for them (all "never" until then).
// Nothing ran it until 2026-12-24, so tickets trashed in July were still in
// the trash in December. Deleting is not re-entrant, hence the overlap guard.
Schedule::command('escalated:purge-expired')->dailyAt('03:35')->onOneServer()->withoutOverlapping(10);

// Short link maintenance — entity-driven expiry + expired link cleanup + analytics retention
Schedule::command('short-links:prune --days=90')->dailyAt('03:00')->onOneServer();

// Privacy — anonymize invitee_email on participants whose entity ended 90+ days ago
Schedule::command('anonymize:stale-invite-emails')->weekly()->sundays()->at('04:00')->onOneServer();

// Privacy — prune expired data export ZIPs (older than 7 days)
Schedule::command('exports:prune --days=7')->dailyAt('04:30')->onOneServer();

// Queue hygiene — keep the failed_jobs dead-letter sink bounded. Notification
// channel jobs that exhaust their Horizon retries land here; without pruning
// the table grows unbounded. Retain 7 days to match Horizon's failed trim.
Schedule::command('queue:prune-failed --hours=168')->dailyAt('04:45')->onOneServer();

// Data integrity — audit checks + automated repair. All operator-facing
// failure mails go to the observability ops inbox (config/observability.php
// ops_recipients) so OBSERVABILITY_OPS_EMAIL is the single seam.
Schedule::command('data:audit')->dailyAt('05:00')->onOneServer()->emailOutputOnFailure(config('observability.ops_recipients'));
Schedule::command('data:repair')->dailyAt('05:15')->onOneServer();

// Log-derived alerting backbone (observability 2026-11-03): AlertableErrorTap
// upserts every stack-channel record at WARNING+ into alertable_errors; these
// two entries are its consumers. scan PAGES critical-pattern matches that
// were never notified (24h freshness) every 5 minutes and retires stale
// non-critical noise; digest is the daily unresolved summary. Email is the
// primary page; emailOutputOnFailure covers a crashed scan/digest run itself.
Schedule::command('observability:scan')
    ->everyFiveMinutes()
    ->onOneServer()
    ->emailOutputOnFailure(config('observability.ops_recipients'));
Schedule::command('observability:digest')
    ->dailyAt('06:30')
    ->onOneServer()
    ->emailOutputOnFailure(config('observability.ops_recipients'));

// Retention — prune Prunable models. Today that is scheduled_task_runs
// (30-day run history + 24h zombie-running sweep) and processed
// notification_batches older than 30 days (cascade clears their items);
// every future Prunable model is covered by this single entry.
Schedule::command('model:prune')->dailyAt('05:45')->onOneServer();

// Location stewardship — non-destructive drift sweep feeding the LocationResource admin queue
Schedule::command('locations:drift-sweep')->dailyAt('05:30')->onOneServer()->emailOutputOnFailure(config('observability.ops_recipients'));

// Location hygiene — the orphan prune (D361): unverified, unmanaged rows
// that no game, campaign or event references, older than the 24h grace
// period, whatever their source. A managed venue has a public page and is
// never an orphan. Unlike the sweep above this one deletes, so it
// carries the overlap mutex too; a failed run pages the ops inbox and the
// count is in the `locations.prune` log line.
Schedule::command('locations:prune-orphans')
    ->dailyAt('04:10')
    ->onOneServer()
    ->withoutOverlapping()
    ->emailOutputOnFailure(config('observability.ops_recipients'));

// Horizon metrics snapshot (powers the throughput/wait-time graphs).
// onOneServer for consistency: harmless with one scheduler container, but a
// second scheduler (mis-configured cron, replica worker) must not double-write
// snapshots and halve the effective retention window.
Schedule::command('horizon:snapshot')->everyFiveMinutes()->onOneServer();

// Scheduled-work health gate (2026-10-23 incident follow-up): runs in the
// FOREGROUND so its real exit code lands in scheduled_task_runs — a FAILURE
// (missed occurrences, failing tasks, broken inventory) flips the Queue
// Health tile's failed_last red and names this command on the Scheduled
// Tasks page. The worker's s6 watchdog covers process health; this covers
// work health.
Schedule::command('schedule:health-check')
    ->hourly()
    ->onOneServer();

// Google Calendar managed sync — drift-healing reconcile sweep (M083/S03-T04,
// D287): one queued per-connection pass over the feed's commitment semantics
// (same job the connect-time backfill dispatches). Cadence comes from
// calendar_sync.sync.reconcile_every_minutes; cron's minute field can only
// step by divisors of 60, so a configured cadence that is not itself a
// divisor rounds to the LARGEST divisor not greater than it — never less
// frequent than configured (the quarter-hour visibility promise the config
// documents), never the every-minute hammer a naive fallback would mint
// (90 → hourly, 45 → every 30, 7 → every 6). withoutOverlapping +
// onOneServer mirror every other sweep entry in this file; the per-connection
// jobs carry the actual Google I/O, so this entry stays a fast dispatch-only
// hop.
$calendarReconcileMinutes = max(1, (int) config('calendar_sync.sync.reconcile_every_minutes', 15));

$calendarReconcileStep = 1;
foreach ([60, 30, 20, 15, 12, 10, 6, 5, 4, 3, 2] as $calendarReconcileDivisor) {
    if ($calendarReconcileDivisor <= $calendarReconcileMinutes) {
        $calendarReconcileStep = $calendarReconcileDivisor;

        break;
    }
}

Schedule::command('calendar:sync-reconcile')
    ->cron(sprintf('*/%d * * * *', $calendarReconcileStep))
    ->withoutOverlapping(10)
    ->onOneServer();
