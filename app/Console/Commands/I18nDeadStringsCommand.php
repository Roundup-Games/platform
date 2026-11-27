<?php

namespace App\Console\Commands;

use App\Services\LangFileParser;
use Illuminate\Console\Command;

/**
 * Detect translation keys that are never referenced in the codebase.
 *
 * Scans all PHP domain files for keys, then searches app/ and resources/ for __() usage.
 * Keys in lang files with zero static references are reported as potentially dead.
 *
 * Dynamic __() calls (where the key is a variable) are tracked and reported separately
 * as "unverifiable" — they may reference dead keys, but static analysis can't confirm.
 *
 * Exit code 0 = no dead strings, 1 = potential dead strings found.
 */
class I18nDeadStringsCommand extends Command
{
    protected $signature = 'i18n:dead-strings
                            {--domain= : Check only a specific domain}
                            {--prune : Interactively remove confirmed dead keys}';

    protected $description = 'Find translation keys that are never referenced in the codebase';

    public function handle(LangFileParser $parser): int
    {
        $primary = $parser->getPrimaryLocale();
        $domains = $this->option('domain') !== null ? [$this->option('domain')] : $parser->getAllDomains();

        $this->info('Scanning codebase for __() usage...');
        $usage = $parser->scanUsage();

        $deadKeys = [];
        $totalKeys = 0;

        foreach ($domains as $domain) {
            $keys = $parser->getKeys($primary, $domain);

            if ($keys === []) {
                continue;
            }

            $totalKeys += count($keys);
            $usedInDomain = $usage['keys'][$domain] ?? [];

            foreach ($keys as $key) {
                if (! isset($usedInDomain[$key])) {
                    $values = $parser->parseDomain($primary, $domain);
                    $deadKeys[] = [
                        'domain' => $domain,
                        'key' => $key,
                        'dotted' => "{$domain}.{$key}",
                        'value' => $values[$key] ?? '',
                    ];
                }
            }
        }

        // Filter out keys that are known to be used dynamically
        // (constructed via __($variable) patterns the static scanner can't follow)
        $deadKeys = $this->filterDynamicKnownKeys($deadKeys, $usage);

        // Report unverifiable dynamic calls
        if ($usage['dynamicCount'] > 0) {
            $this->newLine();
            $this->warn("  ⚠ {$usage['dynamicCount']} dynamic __() calls found — static analysis cannot verify these.");
            $this->line('    Files with dynamic calls:');

            foreach ($usage['dynamicFiles'] as $file) {
                $this->line("    • {$file}");
            }

            $this->newLine();
        }

        if ($deadKeys === []) {
            $this->info("✓ All {$totalKeys} translation keys are referenced in the codebase.");

            return 0;
        }

        // Group by domain for display
        $grouped = collect($deadKeys)->groupBy('domain');

        $this->warn('Found '.count($deadKeys)." potentially dead translation key(s) across {$grouped->count()} domain(s):");
        $this->newLine();

        foreach ($grouped as $domain => $keys) {
            $this->line("  <fg=yellow>{$domain}.php</> ({$keys->count()} dead)");
            $this->table(
                ['Key', 'Value'],
                $keys->map(fn ($k) => [
                    $k['key'],
                    mb_substr($k['value'], 0, 80),
                ])->toArray(),
            );
        }

        // Prune mode — interactively remove
        if ($this->option('prune')) {
            return $this->pruneKeys($parser, $deadKeys);
        }

        $this->newLine();
        $this->line('Run with <fg=cyan>--prune</> to interactively remove confirmed dead keys.');

        return 1;
    }

    /**
     * Filter out keys that are known to be referenced dynamically.
     *
     * These keys are constructed at runtime (e.g., 'notifications.verb_' . $type)
     * and cannot be detected by static analysis. We exclude them based on known
     * dynamic usage patterns from the codebase.
     *
     * @param  list<array{domain: string, key: string, dotted: string, value: string}>  $deadKeys
     * @param  array{keys: array<string, array<string, array<int, string>>>, dynamicCount: int, dynamicFiles: array<int, string>}  $usage
     * @return list<array{domain: string, key: string, dotted: string, value: string}>
     */
    private function filterDynamicKnownKeys(array $deadKeys, array $usage): array
    {
        // Domain files consumed by the framework itself. Laravel core reads
        // these lines without any static __() call in app code — the validator
        // resolves validation.* lines (including nested custom/attributes)
        // dynamically per rule, and the password broker resolves passwords.*
        // by status key — so the static scanner cannot see the usage.
        $frameworkDomains = ['validation', 'passwords'];

        // Domains where all keys with certain prefixes are dynamic.
        // These are constructed via match() blocks or variable assignment
        // before __() — patterns the regex scanner can't follow.
        $dynamicDomainPrefixes = [
            'notifications' => ['verb_', 'display_', 'channel_'],
            'discovery' => ['cat_', 'mech_'],
            // ContactSupport/BillingSupport ISSUE_TYPES const maps
            'support' => ['field_issue_', 'field_billing_issue_'],
            // CapacityService: outcome-selected keys — the flash key by a match()
            // on the outcome, the error key by the validator's message map —
            // rendered by GameDetail through __($result->flashKey) and
            // __($result->errorKey). No literal __() site exists for any key in
            // these two families.
            'games' => ['flash_capacity_', 'error_capacity_'],
            // Settings/AgentTokens: the activity-label const map.
            'settings' => ['activity_'],
            // ParticipantLifecycle: the application-outcome flash map.
            'common' => ['flash_application_'],
        ];

        // Specific keys used via variable-based ternary or match() blocks
        // that the regex ternary scanner can't detect (key is assigned to
        // a variable first, then passed to __()).
        $dynamicVariableKeys = [
            // SessionReminder.php: $titleKey/$bodyKey ternary for 24h vs immediate
            'notifications.push_title_session_reminder',
            'notifications.push_body_session_reminder',
            'notifications.push_title_session_reminder_24h',
            'notifications.push_body_session_reminder_24h',
            // BadgeAwardedNotification.php: preheaderKey() method ternary for
            // award vs upgrade (M081/S01/T02), same shape as subjectKey()/bodyKey()
            'notifications.preheader_badge_awarded',
            'notifications.preheader_badge_upgraded',
            // ModerationNoticeLabels.php: ENTITY_TYPE_KEYS/REASON_FALLBACK_KEY
            // const maps resolved via __(self::…[$type], [], $locale) — the
            // const indirection is invisible to the scanner, and these keys
            // ARE the degradation path (unknown slug → localized fallback
            // instead of the raw key leaking to moderated users). Includes
            // field_reason_community_guidelines, the fallback all four
            // Filament moderation actions use when ticket metadata carries
            // no reason (M081 review: --prune would have deleted them).
            'notifications.entity_type_profile',
            'notifications.entity_type_content',
            'notifications.entity_type_user',
            'notifications.entity_type_game',
            'notifications.entity_type_campaign',
            'notifications.entity_type_team',
            'notifications.field_reason_community_guidelines',
            // DiscordRsvpMenuRenderer.php: $key ternary (cancelled vs
            // completed terminal state) resolved via __($key, [], $locale) —
            // variable indirection the ternary scanner can't follow.
            'notifications.content_rsvp_game_cancelled',
            'notifications.content_rsvp_game_completed',
            // ManagesParticipants.php: $messageKey ternary for waitlist vs bench
            'people.flash_email_invite_waitlisted',
            'people.flash_email_invite_benched',
            // entity-invitation.blade.php: ternary for game vs campaign
            'emails.content_you_re_invited_to_a_game',
            'emails.content_you_re_invited_to_a_campaign',
            // DashboardDiscoveryService: story keys passed positionally to buildCard()
            // (id, title key, desc key, icon, earnedAt) — bare args, not inside __()
            'profile.dashboard_story_veteran_host',
            'profile.dashboard_story_veteran_host_desc',
            'profile.dashboard_story_community_builder',
            'profile.dashboard_story_community_builder_desc',
            'profile.dashboard_story_campaign_commitment',
            'profile.dashboard_story_campaign_commitment_desc',
            'profile.dashboard_story_trusted_voice',
            'profile.dashboard_story_trusted_voice_desc',
            'profile.dashboard_story_explorer',
            'profile.dashboard_story_explorer_desc',
            // nearby-noteworthy.blade.php: map entry => key array
            'profile.dashboard_nearby_friends_going',
            // dashboard.blade.php: $actionKey match() block
            'profile.dashboard_feed_action_created_game',
            'profile.dashboard_feed_action_joined',
            'profile.dashboard_feed_action_completed',
            'profile.dashboard_feed_action_recapped_game',
            'profile.dashboard_feed_action_created_campaign',
            'profile.dashboard_feed_action_joined',
            'profile.dashboard_feed_action_completed',
            'campaigns.activity_scheduled_session_for',
            // BadgeRegistry: definition name/description keys held as registry
            // data and resolved through BadgeCopy. Explicit per key on purpose:
            // the badges.content_badge_ family ALSO has literal __() sites, so a
            // prefix rule would permanently mask real orphans in it.
            'badges.content_badge_campaign_compleat_description',
            'badges.content_badge_campaign_compleat_name',
            'badges.content_badge_chartered_description',
            'badges.content_badge_chartered_name',
            'badges.content_badge_debut_description',
            'badges.content_badge_debut_name',
            'badges.content_badge_first_seat_description',
            'badges.content_badge_first_seat_name',
            'badges.content_badge_founding_table_description',
            'badges.content_badge_founding_table_name',
            'badges.content_badge_guild_linked_description',
            'badges.content_badge_guild_linked_name',
            'badges.content_badge_mentor_description',
            'badges.content_badge_mentor_name',
            'badges.content_badge_regulars_table_description',
            'badges.content_badge_regulars_table_name',
            'badges.content_badge_still_rolling_description',
            'badges.content_badge_still_rolling_name',
            'badges.content_badge_supporting_member_description',
            'badges.content_badge_supporting_member_name',
            'badges.content_badge_trusted_organizer_description',
            'badges.content_badge_trusted_organizer_name',
            // BadgeCopy::tierLabel(): "badges.content_badge_tier_{$tier}" — every
            // tier label resolves through that one interpolated key.
            'badges.content_badge_tier_bronze',
            'badges.content_badge_tier_silver',
            'badges.content_badge_tier_gold',
            'badges.content_badge_tier_year_1',
            'badges.content_badge_tier_year_2',
            'badges.content_badge_tier_year_3',
            'badges.content_badge_tier_year_5',
            // ChangedFieldLabels: LABEL_KEYS fallback reached through a variable.
            'common.field_details',  // ChangedFieldLabels::LABEL_KEYS fallback
            // ChangedFieldLabels::LABEL_KEYS (M084/S04/T02): label keys held as
            // const-map values and resolved through a variable — the same
            // const indirection as ModerationNoticeLabels above. Only these
            // two have no other call site: the type picker labels each type
            // separately and no form renders minimum_requirements.
            'games.field_game_type',
            'games.field_minimum_requirements',
        ];

        return array_values(array_filter($deadKeys, function ($dead) use ($frameworkDomains, $dynamicDomainPrefixes, $dynamicVariableKeys, $usage) {
            $dotted = $dead['dotted'];

            // Framework-consumed domain files (validator / password broker)
            if (in_array($dead['domain'], $frameworkDomains, true)) {
                return false;
            }

            // Check variable-based dynamic keys
            if (in_array($dotted, $dynamicVariableKeys, true)) {
                return false;
            }

            // Check domain-specific dynamic prefixes
            $domain = $dead['domain'];
            $key = $dead['key'];

            if (isset($dynamicDomainPrefixes[$domain])) {
                foreach ($dynamicDomainPrefixes[$domain] as $prefix) {
                    if (str_starts_with($key, $prefix)) {
                        return false;
                    }
                }
            }

            // Check Blade dynamic prefix patterns detected by the scanner
            // e.g. __('games.status_' . $var) registers '__dynamic_prefix__:status_'
            $domainKeys = $usage['keys'][$domain] ?? [];
            foreach ($domainKeys as $usedKey => $files) {
                if (str_starts_with($usedKey, '__dynamic_prefix__:')) {
                    $prefix = substr($usedKey, strlen('__dynamic_prefix__:'));
                    if (str_starts_with($key, $prefix)) {
                        return false;
                    }
                }
            }

            return true;
        }));
    }

    /**
     * @param  list<array{domain: string, key: string, dotted: string, value: string}>  $deadKeys
     */
    private function pruneKeys(LangFileParser $parser, array $deadKeys): int
    {
        $this->newLine();
        $this->info('Prune mode — review each dead key before removal.');
        $this->line('Press <fg=cyan>y</> to remove, <fg=cyan>n</> to keep, <fg=cyan>a</> to remove all remaining, <fg=cyan>q</> to quit.');
        $this->newLine();

        $removed = 0;
        $kept = 0;
        $removeAll = false;
        $locales = $parser->getLocales();

        foreach ($deadKeys as $dead) {
            if ($removeAll) {
                $this->removeKeyFromAllLocales($parser, $locales, $dead['domain'], $dead['key']);
                $removed++;

                continue;
            }

            $this->line("  <fg=yellow>{$dead['dotted']}</>");
            $this->line("    Value: {$dead['value']}");
            $rawChoice = $this->ask('Remove? [y/n/a/q]', 'n');
            $choice = strtolower(is_string($rawChoice) ? $rawChoice : 'n');

            switch ($choice) {
                case 'y':
                    $this->removeKeyFromAllLocales($parser, $locales, $dead['domain'], $dead['key']);
                    $removed++;
                    $this->line('    <fg=green>✓ Removed</>');
                    break;
                case 'a':
                    $removeAll = true;
                    $this->removeKeyFromAllLocales($parser, $locales, $dead['domain'], $dead['key']);
                    $removed++;
                    $this->line('    <fg=green>✓ Removed (all remaining will be auto-removed)</>');
                    break;
                case 'q':
                    break 2;
                default:
                    $kept++;
                    $this->line('    Kept.');
                    break;
            }
        }

        $this->newLine();
        $this->info("Pruned {$removed} key(s), kept {$kept} key(s).");

        return ($removed > 0) ? 0 : 1;
    }

    /**
     * Remove a key from a domain file in all locales.
     *
     * @param  array<int|string, mixed>  $locales
     */
    private function removeKeyFromAllLocales(LangFileParser $parser, array $locales, string $domain, string $key): void
    {
        foreach ($locales as $locale) {
            if (! is_string($locale)) {
                continue;
            }
            $path = lang_path("$locale/$domain.php");

            if (! file_exists($path)) {
                continue;
            }

            $content = file_get_contents($path);
            if ($content === false) {
                continue;
            }

            // Match the key's entire line (including trailing comma and whitespace)
            // Handles both single-line and multi-line array entries
            $pattern = "/^\s*'".preg_quote($key, '/')."'\s*=>\s*[^,]+,?\s*$/m";

            if (preg_match($pattern, $content) === 1) {
                $replaced = preg_replace($pattern, '', $content);
                if ($replaced !== null) {
                    $content = $replaced;
                }
                // Clean up double blank lines left by removal
                $cleaned = preg_replace("/\n{3,}/", "\n\n", $content);
                if ($cleaned !== null) {
                    $content = $cleaned;
                }
                file_put_contents($path, $content);
            }
        }
    }
}
