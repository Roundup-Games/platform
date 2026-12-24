<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI', config('app.url').'/auth/google/callback'),
        // Minimal no-approval scope set per M056/D-1. Widening requires an
        // explicit decision — document the change here so the scope set
        // stays the application's assertion, not a Socialite default.
        'scope' => ['openid', 'email', 'profile'],
    ],

    'discord' => [
        'client_id' => env('DISCORD_CLIENT_ID'),
        'client_secret' => env('DISCORD_CLIENT_SECRET'),
        'redirect' => env('DISCORD_REDIRECT_URI', config('app.url').'/auth/discord/callback'),
        // Bot application token shared with the M057 Interactions endpoint
        // (D118). Used by DiscordWebhookClient for all REST push (card posts,
        // edits, deletes) — NO gateway, NO webhook URL (D117 thin push+REST).
        'bot_token' => env('DISCORD_BOT_TOKEN'),
        // ── Interactions endpoint (S03/T01) ─────────────────────────────
        // Ed25519 public key (hex) from the Discord Developer Portal →
        // General Information → "Public Key". Used by
        // DiscordInteractionVerifier to verify the X-Signature-Ed25519 header
        // Discord signs every interaction with, over (timestamp + raw body).
        // Rotatable in the portal — read from env, never hardcode. If unset or
        // invalid the verifier fails CLOSED: every request 401s. There is no
        // bypass path — Discord revokes the interactions URL on repeated bad
        // probes, so verification must run on every request.
        'bot_public_key' => env('DISCORD_BOT_PUBLIC_KEY'),
        // The bot's application id (snowflake) from the Developer Portal →
        // General Information → "Application ID". Needed (S03/T03) to build
        // the @original / follow-up PATCH URLs for deferred responses. Stored
        // here alongside the public key so the Interactions config sits in
        // one block.
        'bot_application_id' => env('DISCORD_BOT_APPLICATION_ID'),
        // Discord REST base URL. Pinned to the stable v10 API.
        'api_base_url' => env('DISCORD_API_BASE_URL', 'https://discord.com/api/v10'),
        // ── Bot install credentials (T06) ──────────────────────────────
        // Distinct from the login OAuth client above: the bot is a separate
        // Discord application (D118 — the bot application shared with the
        // Interactions endpoint). The landlord authorizes the bot into their
        // guild via the OAuth2 add-app flow (bot + applications.commands
        // scopes), which round-trips to the bot callback below.
        // Defaulting the bot client id/secret to the login client lets a
        // single-application setup work out of the box; production sets
        // DISCORD_BOT_CLIENT_ID / DISCORD_BOT_CLIENT_SECRET when the bot is
        // a separate application.
        'bot_client_id' => env('DISCORD_BOT_CLIENT_ID', env('DISCORD_CLIENT_ID')),
        'bot_client_secret' => env('DISCORD_BOT_CLIENT_SECRET', env('DISCORD_CLIENT_SECRET')),
        'bot_redirect_uri' => env('DISCORD_BOT_REDIRECT_URI', config('app.url').'/discord/install/callback'),
        // Onboarding message posted to the games channel on a fresh install
        // (T06). Null disables the message.
        'install_onboarding_message' => env('DISCORD_INSTALL_ONBOARDING_MESSAGE', null),
        // Master switch for the DiscordPublisher chokepoint observer wiring
        // (T05). When false, GameObserver does NOT dispatch PublishGameToDiscord,
        // so the existing test suite (QUEUE_CONNECTION=sync) is unaffected by
        // Discord card-posting. The publisher itself is inert until a guild is
        // mapped + an organizer opts in (T06/T07), but this flag lets ops keep
        // the dispatch path fully off until M057 ships. Enable per-test via
        // config(['services.discord.publishing_enabled' => true]).
        'publishing_enabled' => env('DISCORD_PUBLISHING_ENABLED', false),
        // S04: debounce window (seconds) for the RefreshDiscordCard card-refresh
        // job. Roster churn (a join / drop / waitlist promotion / bench
        // placement) never re-saves the Game, so GameObserver::saved() (which
        // dispatches PublishGameToDiscord) never fires and the card goes stale.
        // RefreshDiscordCard closes that gap: ShouldBeUnique keyed on gameId + a
        // delay equal to this window coalesces rapid roster churn into a single
        // edit-in-place refresh per game (the lock is held while the job is
        // delayed, so a burst of joins/drops produces one PATCH, not N). 15s
        // is short enough that a roster change is visible on the card within a
        // request cycle yet long enough to absorb a host importing several
        // players at once. Override per-env; the existing sync-queue test suite
        // is unaffected because the observer dispatch is itself gated behind
        // publishing_enabled above.
        'card_refresh_debounce_seconds' => env('DISCORD_CARD_REFRESH_DEBOUNCE_SECONDS', 15),
        // Whether the bot opens a per-session thread on each posted card
        // (D116 follow-up). On first publish the bot creates a public thread
        // anchored on the card message — one conversation space per session —
        // tracked on discord_card_messages.thread_id so re-publishes never
        // spawn a second thread. On unpublish the thread is locked (not
        // deleted), preserving its conversation. Best-effort: a guild that
        // hasn't granted the bot Create Public Threads / Send in Threads gets
        // no thread, but the card still posts. No pings — members rely on
        // Discord's own thread/channel notifications.
        // Default ON (M059/S04): a per-session thread is the conversation
        // space the card's 'My seat' button lives in, so the feature ships
        // enabled. A guild that hasn't granted the bot Create Public Threads /
        // Send in Threads gets a graceful 403 skip (no thread, card still
        // posts) — see DiscordPublisher::ensureThread(). Override per-env to
        // turn threads off globally.
        'session_threads_enabled' => env('DISCORD_SESSION_THREADS_ENABLED', true),
        // Discord OAuth scopes asserted by OAuthController::redirect().
        //   - identify + email: login + attribution (no Discord approval cycle).
        //   - guilds: added by M057/D119 to power organizer auto-discovery —
        //     lets roundup read the user's guild membership so roundup-enabled
        //     servers they are present in surface in the GM workspace with a
        //     per-guild opt-in prompt. This reverses the "no guilds in Y1"
        //     portion of M056/D-1.
        // The config block stays the application-owned assertion of the scope
        // set (not a Socialite default); widening must be a conscious decision
        // here so the requested surface is always auditable.
        'scope' => ['identify', 'email', 'guilds'],
    ],

    'turnstile' => [
        // Cloudflare Turnstile bot check on public forms (the guest contact
        // form). It is on when both keys are set. The switch takes the check
        // off without touching the keys — an outage of challenges.cloudflare.com
        // turns the form away (fail closed), so leave it off rather than
        // remove the keys until Cloudflare is back. With the check off, the
        // form still runs its honeypot, time trap and per-mailbox limit.
        'enabled' => (bool) env('TURNSTILE_ENABLED', true),
        // Keys: Cloudflare dashboard → Turnstile → Add widget.
        'site_key' => env('TURNSTILE_SITE_KEY'),
        'secret' => env('TURNSTILE_SECRET'),
        'verify_url' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
        // Svix signing secret from the Resend webhook dashboard. Used by
        // ResendWebhookController to verify inbound delivery/bounce/complaint
        // events. Format: whsec_<base64>.
        'webhook_secret' => env('RESEND_WEBHOOK_SECRET'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'bgg' => [
        'base_url' => env('BGG_API_BASE_URL', 'https://boardgamegeek.com/xmlapi2'),
        'token' => env('BGG_API_TOKEN'),
        'rate_limit_seconds' => env('BGG_RATE_LIMIT_SECONDS', 2),
    ],

    'vapid' => [
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
        'subject' => env('APP_URL'),
    ],

    'cloudflare' => [
        'zone_id' => env('CF_ZONE_ID'),
        'api_token' => env('CF_API_TOKEN'),
    ],

    /*
    |--------------------------------------------------------------------------
    | IndexNow
    |--------------------------------------------------------------------------
    | Ownership key for the IndexNow protocol (instant indexing with Bing,
    | Yandex, Seznam, and Naver). The key is served publicly at /{key}.txt
    | (IndexNowKeyController) — it is an ownership proof, not a secret.
    | Empty key disables the whole pipeline (observer no-ops, route 404s).
    */
    'indexnow' => [
        'key' => env('INDEXNOW_KEY'),
        'endpoint' => env('INDEXNOW_ENDPOINT', 'https://api.indexnow.org/indexnow'),
    ],

    /*
    |--------------------------------------------------------------------------
    | PageSpeed Insights
    |--------------------------------------------------------------------------
    | Free API key for Core Web Vitals monitoring (config/cwv.php templates,
    | cwv:check command). Empty key disables the monitoring loop.
    */
    'pagespeed' => [
        'key' => env('PAGESPEED_API_KEY'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Google Search Console
    |--------------------------------------------------------------------------
    | Service-account credentials (base64 JSON) for the read-only search
    | analytics pipeline. The SA email must be a Full user on the property.
    | Site identifier: domain properties use the sc-domain: prefix.
    */
    'gsc' => [
        'credentials' => env('GSC_CREDENTIALS_JSON_BASE64'),
        'site' => env('GSC_SITE_URL', 'sc-domain:roundup.games'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Nominatim (OpenStreetMap geocoding)
    |--------------------------------------------------------------------------
    | GeocodingService is the only caller (.ai/rules/app.md: outbound HTTP lives
    | in client classes). The public server's usage policy requires an
    | identifying User-Agent and caps use at one request per second; the
    | app-wide limiter in GeocodingService enforces the cap, and this entry
    | makes the endpoint switchable by environment (D354, D360). No secrets.
    */
    'nominatim' => [
        'base_url' => env('NOMINATIM_BASE_URL', 'https://nominatim.openstreetmap.org'),
        'user_agent' => env('NOMINATIM_USER_AGENT', config('app.name').'/'.app()->version()),
    ],

];
