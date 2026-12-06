<?php

/**
 * Log-derived alerting configuration (observability 2026-11-03).
 *
 * The backbone: AlertableErrorTap records every stack-channel log record at
 * WARNING or above into alertable_errors; observability:scan (every 5 min)
 * pages the operator about critical-pattern matches; observability:digest
 * (daily 06:30) sends the consolidated unresolved summary. These are
 * internal operator surfaces — no locale handling applies.
 */

return [

    /*
    |--------------------------------------------------------------------------
    | Alertable Error Tap
    |--------------------------------------------------------------------------
    |
    | Master switch for App\Logging\AlertableErrorTap (wired into the default
    | stack channel). The test suite disables it via phpunit.xml so unrelated
    | feature tests do not write rows for every warning they emit; tap tests
    | opt back in per test. Everything is fail-safe: with the tap off, logging
    | behaves exactly as before.
    |
    */

    'tap_enabled' => env('OBSERVABILITY_TAP_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Critical Patterns (pages, not just digests)
    |--------------------------------------------------------------------------
    |
    | observability:scan pages the operator (email + optional Discord) about
    | unnotified alertable_errors rows whose message matches any of these
    | patterns — case-insensitive regex (see CriticalPatternMatcher; an entry
    | that is not valid regex degrades to a literal substring match).
    |
    | Curated against the platform's known canary messages: sweep failures
    | (badges/discovery/waitlist), notification batches past the flush attempt
    | bound (their events are never delivered), the schedule health gate's
    | degradation signal, and Paddle's manual-reconciliation warnings. Add a
    | pattern when a new error log means "an operator must look at this".
    |
    */

    'critical_patterns' => [
        'badges.sweep.',
        'discovery.sweep.',
        'waitlist.sweep.',
        'notification_batch.abandoned',
        'schedule.health.',
        'paddle webhook.*manual reconciliation',
        'needs manual reconciliation',
        // Deliberately absent: 'js.runtime_error' (client-side noise, added
        // in parallel work) — it lands in alertable_errors like every other
        // error-level log and surfaces in the daily digest only; it must
        // never page.
    ],

    /*
    |--------------------------------------------------------------------------
    | Client Error Beacon
    |--------------------------------------------------------------------------
    |
    | The browser's runtime-error beacon (POST /client-errors) files each
    | distinct error as its own alertable_errors row
    | (App\Services\ClientErrorReport). Listed here is what it turns away
    | because it is the visitor's device, not the application:
    |
    | - ignored_messages: a device that refuses or cannot deliver a
    |   position, and the browser's own ResizeObserver notices. The first
    |   row the register ever held for browser errors was a position
    |   request that timed out — 130 occurrences, none of them a fault here.
    | - ignored_file_prefixes: scripts injected by browser extensions.
    |
    | digest_rows caps how many browser-error rows the daily digest carries.
    | They are filed per distinct error, so one misbehaving extension could
    | otherwise fill the digest and push server errors out of it.
    |
    */

    'client_errors' => [
        'ignored_messages' => [
            'Location request timed out.',
            'User denied Geolocation',
            'Location information is unavailable.',
            'ResizeObserver loop limit exceeded',
            'ResizeObserver loop completed with undelivered notifications',
        ],

        'ignored_file_prefixes' => [
            'chrome-extension://',
            'moz-extension://',
            'safari-web-extension://',
            'safari-extension://',
        ],

        'digest_rows' => 10,
    ],

    /*
    |--------------------------------------------------------------------------
    | Operator Recipients
    |--------------------------------------------------------------------------
    |
    | Recipients for every operator mail: the scan's critical pages, the daily
    | digest, and the scheduler's emailOutputOnFailure covers for the
    | observability/data-audit/locations-drift commands (routes/console.php
    | reads this same list). Comma-separated OBSERVABILITY_OPS_EMAIL — must be
    | a real, monitored inbox; the fallback to MAIL_FROM_ADDRESS only suits
    | local dev where that address is the developer's own (in production it is
    | noreply@, which is a black hole: confirmed 2026-11-21 when the daily
    | digest mailed itself). Internal ops surface: plain EN.
    |
    */

    'ops_recipients' => array_values(array_filter(array_map('trim', explode(',', (string) (env('OBSERVABILITY_OPS_EMAIL') ?: env('MAIL_FROM_ADDRESS', 'hello@example.com')))))),

    /*
    |--------------------------------------------------------------------------
    | Discord Page (optional second channel)
    |--------------------------------------------------------------------------
    |
    | An incoming Discord webhook URL (the URL itself carries its auth —
    | DiscordWebhookClient's bot-token REST API is a different surface). When
    | set AND page_discord is true, observability:scan also posts a compact
    | embed there. Email pages regardless; Discord is an opt-in extra pipe
    | (posted via DiscordAlertWebhook: one attempt, 3s timeout, catch-all).
    |
    */

    'discord_webhook_url' => env('OBSERVABILITY_DISCORD_WEBHOOK_URL'),

    'page_discord' => (bool) env('OBSERVABILITY_PAGE_DISCORD', false),

];
