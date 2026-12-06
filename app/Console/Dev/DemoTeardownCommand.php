<?php

namespace App\Console\Dev;

use App\Models\Campaign;
use App\Models\Game;
use App\Models\User;
use App\Services\CityDirectoryService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class DemoTeardownCommand extends Command
{
    protected $signature = 'demo:teardown
        {--force : Skip confirmation prompt}
        {--dry-run : Preview what would be deleted without actually deleting}';

    protected $description = 'Remove all demo/test users, games, campaigns, and side effects.';

    public function handle(): int
    {
        // Registration-gated to non-production (AppServiceProvider), but guard
        // here too so direct instantiation can never run against live data.
        if (app()->environment('production', 'prod', 'live', 'staging')) {
            $this->error('demo:teardown is a development tool and is disabled in production.');

            return self::FAILURE;
        }

        // filter_var over a cast — see DemoSeedCommand::handle() for why.
        $dryRun = filter_var($this->option('dry-run'), FILTER_VALIDATE_BOOLEAN);
        $force = filter_var($this->option('force'), FILTER_VALIDATE_BOOLEAN);
        $marker = DemoSeedCommand::MARKER;

        $demoUserIds = User::where('email', 'like', '%@example.org')
            ->where('bio', 'like', "%{$marker}%")
            ->pluck('id');

        if ($demoUserIds->isEmpty()) {
            $this->warn('No demo users found. Nothing to tear down.');

            return self::SUCCESS;
        }

        $this->info("Found {$demoUserIds->count()} demo users.");

        if ($dryRun) {
            $this->warn('🔍 DRY RUN — no data will be deleted.');
            $this->newLine();
        } elseif (! $force && ! $this->confirm('Proceed with teardown? This deletes all demo users and data.')) {
            $this->info('Aborted.');

            return self::SUCCESS;
        }

        // Collect IDs via chunked lookups to avoid PDO 65535 parameter limit.
        // All demo data is created by demo users, so owner_id is sufficient.
        $demoGameIds = $this->chunkedPluck(Game::query(), 'id', 'owner_id', $demoUserIds);
        $demoCampaignIds = $this->chunkedPluck(Campaign::query(), 'id', 'owner_id', $demoUserIds);
        $this->info("Found {$demoGameIds->count()} games and {$demoCampaignIds->count()} campaigns.");

        if ($dryRun) {
            $this->info('Would delete:');
            $this->table(['Table / Resource', 'Count'], [
                ['demo users', number_format($demoUserIds->count())],
                ['games', number_format($demoGameIds->count())],
                ['campaigns', number_format($demoCampaignIds->count())],
                ['reviews (on demo games/campaigns)', 'all matching'],
                ['game_participants', 'all matching'],
                ['game_applications', 'all matching'],
                ['campaign_participants', 'all matching'],
                ['campaign_applications', 'all matching'],
                ['session_zero_surveys + versions + confirmations (charters)', 'all matching'],
                ['session_debriefings', 'all matching'],
                ['campaign_goals', 'all matching'],
                ['character_state_changes', 'all matching'],
                ['game_bulletins (on demo games)', 'all matching'],
                ['attendance_reports', 'all matching'],
                ['notifications', 'all matching'],
                ['activity_logs', 'all matching'],
                ['user_relationships', 'all matching'],
                ['gm_profiles', 'all matching'],
                ['gm_social_links', 'all matching'],
                ['local_subscriptions', 'all matching'],
                ['customers, subscriptions, subscription_items, transactions (billing)', 'all matching'],
                ['teams + team_members (demo-created)', 'all matching'],
                ['user_game_system_preferences', 'all matching'],
                ['user_vibe_preferences', 'all matching'],
                ['linked_accounts', 'all matching'],
                ['push_subscriptions', 'all matching'],
                ['nearby_discovery_views', 'all matching'],
                ['model_has_roles', 'all matching'],
                ['model_has_permissions', 'all matching'],
                ['media', 'all matching'],
                ['short_links', 'all matching'],
                ['short_link_hits (cascaded)', 'all matching'],
                ['events (demo organizers)', 'all matching'],
                ['event_announcements (by event)', 'all matching'],
                ['event_registrations (by event)', 'all matching'],
                ['discord_guilds (demo-owned)', 'all matching'],
                ['discord_guild_organizers', 'all matching'],
                ['badge_user (cascaded on user delete)', 'all matching'],
                ['badge_events (cascaded on badge_user delete)', 'all matching'],
                ['locations (demo-seed)', 'all matching'],
            ]);
            $this->newLine();
            $this->warn('⚠ No data was deleted. Run without --dry-run to actually tear down.');

            return self::SUCCESS;
        }

        // Collect GM profile IDs (chunked)
        $gmProfileIds = $this->chunkedPluck(DB::table('gm_profiles'), 'id', 'user_id', $demoUserIds);

        // Delete leaf tables first, root entities last.
        // All operations use chunked deletes to stay under PDO's 65535 parameter limit.

        // Step 1: Session-related leaf tables
        $this->info('Deleted '.$this->chunkedDelete('session_debriefings', 'game_id', $demoGameIds).' from session_debriefings.');
        $this->info('Deleted '.$this->chunkedDelete('attendance_reports', 'game_id', $demoGameIds).' from attendance_reports.');

        // Campaign journal entries by game_id and author (demo recaps,
        // previously_on drafts, goals, state changes)
        $journalDeleted = $this->chunkedDelete('campaign_journal_entries', 'game_id', $demoGameIds);
        $journalDeleted += $this->chunkedDelete('campaign_journal_entries', 'author_user_id', $demoUserIds);
        $journalDeleted += $this->chunkedDelete('campaign_journal_entries', 'campaign_id', $demoCampaignIds);
        $this->info("Deleted {$journalDeleted} from campaign_journal_entries.");

        $poDrafts = $this->chunkedDelete('previously_on_drafts', 'game_id', $demoGameIds);
        $poDrafts += $this->chunkedDelete('previously_on_drafts', 'campaign_id', $demoCampaignIds);
        $this->info("Deleted {$poDrafts} from previously_on_drafts.");

        // Campaign depth: goals, character changes and host bulletins. Each
        // cascades from its campaign or game, but the teardown stays explicit
        // and countable (same as every table above).
        $goalCount = $this->chunkedDelete('campaign_goals', 'campaign_id', $demoCampaignIds);
        $this->info("Deleted {$goalCount} from campaign_goals.");

        $stateCount = $this->chunkedDelete('character_state_changes', 'campaign_id', $demoCampaignIds);
        $this->info("Deleted {$stateCount} from character_state_changes.");

        $bulletinCount = $this->chunkedDelete('game_bulletins', 'game_id', $demoGameIds);
        $this->info("Deleted {$bulletinCount} from game_bulletins.");

        // Charters live in the session_zero_* tables (the table names predate
        // the feature's name). A survey cascades from its campaign and takes
        // its versions and confirmations with it.
        $charterIds = $this->chunkedPluck(DB::table('session_zero_surveys'), 'id', 'campaign_id', $demoCampaignIds);
        $charterCount = $this->chunkedDelete('session_zero_confirmations', 'session_zero_survey_id', $charterIds);
        $charterCount += $this->chunkedDelete('session_zero_survey_versions', 'session_zero_survey_id', $charterIds);
        $charterCount += $this->chunkedDelete('session_zero_surveys', 'id', $charterIds);
        $this->info("Deleted {$charterCount} from the charter tables (session_zero_*).");

        // Step 2: Reviews
        $reviewCount = $this->chunkedDeleteWith('reviews', 'reviewable_id', $demoGameIds, 'reviewable_type', (new Game)->getMorphClass());
        $reviewCount += $this->chunkedDeleteWith('reviews', 'reviewable_id', $demoCampaignIds, 'reviewable_type', (new Campaign)->getMorphClass());
        if ($gmProfileIds->isNotEmpty()) {
            $reviewCount += $this->chunkedDelete('reviews', 'gm_profile_id', $gmProfileIds);
        }
        $this->info("Deleted {$reviewCount} from reviews.");

        // Step 3: Participants + applications
        $this->info('Deleted '.$this->chunkedDelete('game_participants', 'game_id', $demoGameIds).' from game_participants.');
        $this->info('Deleted '.$this->chunkedDelete('game_applications', 'game_id', $demoGameIds).' from game_applications.');
        $this->info('Deleted '.$this->chunkedDelete('campaign_participants', 'campaign_id', $demoCampaignIds).' from campaign_participants.');
        $this->info('Deleted '.$this->chunkedDelete('campaign_applications', 'campaign_id', $demoCampaignIds).' from campaign_applications.');

        // Step 4: Notifications + activity logs
        $this->info('Deleted '.$this->chunkedDeleteWith('notifications', 'notifiable_id', $demoUserIds, 'notifiable_type', (new User)->getMorphClass()).' from notifications.');
        $this->info('Deleted '.$this->chunkedDelete('activity_logs', 'user_id', $demoUserIds).' from activity_logs.');

        // Step 5: Social graph — follows to and from demo users
        $relCount = $this->chunkedDelete('user_relationships', 'user_id', $demoUserIds);
        $relCount += $this->chunkedDelete('user_relationships', 'related_user_id', $demoUserIds);
        $this->info("Deleted {$relCount} from user_relationships.");
        $this->warn('  Note: Any follows to/from demo users by real users were also removed.');

        // Step 6: GM data + preferences + accounts
        $userTables = [
            'gm_social_links', 'gm_profiles', 'local_subscriptions',
            'user_game_system_preferences', 'user_vibe_preferences',
            'linked_accounts', 'push_subscriptions', 'nearby_discovery_views',
            'discord_guild_organizers',
        ];
        foreach ($userTables as $table) {
            $this->info('Deleted '.$this->chunkedDelete($table, 'user_id', $demoUserIds)." from {$table}.");
        }
        $this->info('Deleted '.$this->chunkedDeleteWith('model_has_roles', 'model_id', $demoUserIds, 'model_type', (new User)->getMorphClass()).' from model_has_roles.');
        $this->info('Deleted '.$this->chunkedDeleteWith('model_has_permissions', 'model_id', $demoUserIds, 'model_type', (new User)->getMorphClass()).' from model_has_permissions.');

        // Step 6b: Teams and billing records. A team cascades from its
        // creator and a member row from its member, but they are deleted
        // here like every other table. The four billing tables have no
        // foreign key at all: without this they would outlive the demo and
        // keep pointing at deleted members.
        $teamIds = $this->chunkedPluck(DB::table('teams'), 'id', 'created_by', $demoUserIds);
        $teamMemberCount = $this->chunkedDelete('team_members', 'team_id', $teamIds);
        $teamMemberCount += $this->chunkedDelete('team_members', 'user_id', $demoUserIds);
        $teamDeleted = $this->chunkedDelete('teams', 'created_by', $demoUserIds);
        $this->info("Deleted {$teamMemberCount} from team_members and {$teamDeleted} teams.");

        $subscriptionIds = $this->chunkedPluck(DB::table('subscriptions'), 'id', 'billable_id', $demoUserIds);
        $billingCount = $this->chunkedDelete('subscription_items', 'subscription_id', $subscriptionIds);
        $billingCount += $this->chunkedDelete('subscriptions', 'billable_id', $demoUserIds);
        $billingCount += $this->chunkedDelete('transactions', 'billable_id', $demoUserIds);
        $billingCount += $this->chunkedDelete('customers', 'billable_id', $demoUserIds);
        $this->info("Deleted {$billingCount} billing records (customers, subscriptions, items, transactions).");

        // Step 7: Media + short links
        $mediaCount = $this->chunkedDeleteWith('media', 'model_id', $demoUserIds, 'model_type', (new User)->getMorphClass());
        $mediaCount += $this->chunkedDeleteWith('media', 'model_id', $demoGameIds, 'model_type', (new Game)->getMorphClass());
        $mediaCount += $this->chunkedDeleteWith('media', 'model_id', $demoCampaignIds, 'model_type', (new Campaign)->getMorphClass());
        $this->info("Deleted {$mediaCount} media records.");

        $slCount = $this->chunkedDelete('short_links', 'user_id', $demoUserIds);
        $slCount += $this->chunkedDeleteWith('short_links', 'linkable_id', $demoGameIds, 'linkable_type', (new Game)->getMorphClass());
        $slCount += $this->chunkedDeleteWith('short_links', 'linkable_id', $demoCampaignIds, 'linkable_type', (new Campaign)->getMorphClass());
        $this->info("Deleted {$slCount} short links.");

        // Step 7b: Demo events (+ registrations/announcements) and Discord
        // guilds (badge-cohort fixtures, M069/S05/T5). Events go before games
        // so linked tables' event_id FK detaches cleanly; guilds and their
        // opt-ins before users for the same reason. Every FK involved would
        // also cascade, but the teardown stays explicit and countable.
        $demoEventIds = $this->chunkedPluck(DB::table('events'), 'id', 'organizer_id', $demoUserIds);
        $erCount = $this->chunkedDelete('event_registrations', 'event_id', $demoEventIds);
        $eaCount = $this->chunkedDelete('event_announcements', 'event_id', $demoEventIds);
        $this->info("Deleted {$erCount} from event_registrations and {$eaCount} from event_announcements.");

        $eventDeleted = 0;
        foreach ($demoEventIds->chunk(2000) as $chunk) {
            $eventDeleted += DB::table('events')->whereIn('id', $chunk)->delete();
        }
        $this->info("Deleted {$eventDeleted} demo events.");

        $this->info('Deleted '.$this->chunkedDelete('discord_guilds', 'owner_user_id', $demoUserIds).' demo-owned Discord guilds.');

        // Step 8: Games and campaigns (root entities)
        $gameDeleted = 0;
        foreach ($demoGameIds->chunk(2000) as $chunk) {
            $deleted = Game::whereIn('id', $chunk)->delete();
            $gameDeleted += is_int($deleted) ? $deleted : 0;
        }
        $this->info("Deleted {$gameDeleted} games.");

        $campaignDeleted = 0;
        foreach ($demoCampaignIds->chunk(2000) as $chunk) {
            $deleted = Campaign::whereIn('id', $chunk)->delete();
            $campaignDeleted += is_int($deleted) ? $deleted : 0;
        }
        $this->info("Deleted {$campaignDeleted} campaigns.");

        // Step 9: Users — batched
        $bar = $this->output->createProgressBar($demoUserIds->count());
        $bar->setRedrawFrequency(200);
        $bar->start();
        $userDeleted = 0;
        foreach ($demoUserIds->chunk(2000) as $chunk) {
            $userDeleted += DB::table('users')->whereIn('id', $chunk)->delete();
            $bar->advance(count($chunk));
        }
        $bar->finish();
        $this->newLine();
        $this->info("Deleted {$userDeleted} demo users.");

        // Step 10: Locations (by source tag)
        $locCount = DB::table('locations')->where('source', 'demo-seed')->delete();
        $this->info("Deleted {$locCount} demo locations.");

        // Hub pages list their venues from a cache, and a hub's snapshot
        // columns (members, upcoming activity, verified venues) are written
        // by the hourly recompute — both would keep showing the demo's
        // numbers until then. The hubs themselves stay: they are real
        // cities, and what the seeder wrote on them (curation, the
        // registry's cells) describes those cities, not the demo.
        app(CityDirectoryService::class)->forgetAll();

        if (Artisan::call('cityhubs:recompute') !== self::SUCCESS) {
            $this->warn('Hub snapshots were not refreshed — run "php artisan cityhubs:recompute".');
        }

        // Clear caches
        $cleared = 0;
        $scopes = ['week', 'feed', 'contributions', 'opportunities'];
        foreach ($demoUserIds->chunk(200) as $chunk) {
            $keys = [];
            foreach ($chunk as $id) {
                $id = to_string_id($id);
                foreach ($scopes as $s) {
                    $keys[] = "dashboard:{$id}:{$s}";
                }
            }
            Cache::deleteMultiple($keys);
            $cleared += count($keys);
        }
        $this->info("Cleared {$cleared} cache entries.");

        // Verify
        $this->newLine();
        $this->info('Verifying...');
        $remainUsers = User::where('email', 'like', '%@example.org')
            ->where('bio', 'like', "%{$marker}%")->count();

        $remainGames = DB::table('games')
            ->whereRaw('name::text LIKE ?', ["%{$marker}%"])
            ->count();
        $remainCampaigns = DB::table('campaigns')
            ->whereRaw('name::text LIKE ?', ["%{$marker}%"])
            ->count();
        $remainEvents = DB::table('events')
            ->whereIn('organizer_id', $demoUserIds)
            ->count();

        $remainVenues = DB::table('locations')
            ->where('source', 'demo-seed')
            ->count();

        // Counted in chunks: a full demo has more users than one query
        // may bind.
        $remainNotifications = 0;
        $remainBilling = 0;

        foreach ($demoUserIds->chunk(2000) as $chunk) {
            $remainNotifications += DB::table('notifications')->whereIn('notifiable_id', $chunk)->count();

            // The billing tables have no foreign key — this is the only
            // check that can catch a record left behind.
            foreach (['customers', 'subscriptions', 'transactions'] as $table) {
                $remainBilling += DB::table($table)->whereIn('billable_id', $chunk)->count();
            }
        }

        $remainTeams = DB::table('teams')->whereIn('created_by', $demoUserIds)->count();
        $remainBilling += $this->chunkedCount('subscription_items', 'subscription_id', $subscriptionIds);

        $this->table(
            ['Check', 'Expected', 'Actual', 'OK'],
            [
                ['Users', '0', (string) $remainUsers, $remainUsers === 0 ? '✅' : '❌'],
                ['Games', '0', (string) $remainGames, $remainGames === 0 ? '✅' : '❌'],
                ['Campaigns', '0', (string) $remainCampaigns, $remainCampaigns === 0 ? '✅' : '❌'],
                ['Events', '0', (string) $remainEvents, $remainEvents === 0 ? '✅' : '❌'],
                ['Venues', '0', (string) $remainVenues, $remainVenues === 0 ? '✅' : '❌'],
                ['Notifications', '0', (string) $remainNotifications, $remainNotifications === 0 ? '✅' : '❌'],
                ['Teams', '0', (string) $remainTeams, $remainTeams === 0 ? '✅' : '❌'],
                ['Billing records', '0', (string) $remainBilling, $remainBilling === 0 ? '✅' : '❌'],
            ]
        );

        $this->newLine();
        $this->info('=== Demo Teardown Complete ===');

        return self::SUCCESS;
    }

    /**
     * Pluck IDs from a query in chunks to stay under PDO's 65535 parameter limit.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  EloquentBuilder<TModel>|QueryBuilder  $query
     * @param  Collection<int, mixed>  $ids
     * @return Collection<int, mixed>
     */
    private function chunkedPluck(EloquentBuilder|QueryBuilder $query, string $pluckColumn, string $whereColumn, Collection $ids, int $chunkSize = 2000): Collection
    {
        $result = collect();
        foreach ($ids->chunk($chunkSize) as $chunk) {
            $result = $result->merge(
                (clone $query)->whereIn($whereColumn, $chunk)->pluck($pluckColumn)
            );
        }

        return $result->unique()->values();
    }

    /**
     * Rows of a table that match a column over a list of ids, counted in
     * chunks to stay under PDO's 65535 parameter limit.
     *
     * @param  Collection<int, mixed>  $ids
     */
    private function chunkedCount(string $table, string $column, Collection $ids): int
    {
        $total = 0;

        foreach ($ids->chunk(2000) as $chunk) {
            $total += DB::table($table)->whereIn($column, $chunk)->count();
        }

        return $total;
    }

    /**
     * Delete rows in chunks to stay under PDO's 65535 parameter limit.
     *
     * @param  Collection<int, mixed>  $ids
     */
    private function chunkedDelete(string $table, string $column, Collection $ids, int $chunkSize = 2000): int
    {
        $total = 0;
        foreach ($ids->chunk($chunkSize) as $chunk) {
            $total += DB::table($table)->whereIn($column, $chunk)->delete();
        }

        return $total;
    }

    /**
     * Delete rows in chunks with an additional static condition.
     * WHERE $extraColumn = $extraValue AND $column IN ($chunk).
     *
     * @param  Collection<int, mixed>  $ids
     */
    private function chunkedDeleteWith(string $table, string $column, Collection $ids, string $extraColumn, string $extraValue, int $chunkSize = 2000): int
    {
        $total = 0;
        foreach ($ids->chunk($chunkSize) as $chunk) {
            $total += DB::table($table)
                ->where($extraColumn, $extraValue)
                ->whereIn($column, $chunk)
                ->delete();
        }

        return $total;
    }
}
