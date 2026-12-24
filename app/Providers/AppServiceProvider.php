<?php

namespace App\Providers;

use App\Console\Dev\CwvDemoSeedCommand;
use App\Console\Dev\DemoSeedCommand;
use App\Console\Dev\DemoTeardownCommand;
use App\Console\Dev\NotificationsPushTestCommand;
use App\Console\Dev\PostHogTestEvent;
use App\Dto\CitySummary;
use App\Events\MembershipActivated;
use App\Http\Middleware\McpAuthentication;
use App\Listeners\DropDemoDomainMail;
use App\Listeners\LogMailMessageSent;
use App\Listeners\LogNotificationDelivery;
use App\Listeners\RecordScheduledTaskRun;
use App\Listeners\RecordUserSignIn;
use App\Listeners\SuppressAutomatedTicketStatusNotifications;
use App\Mcp\Support\McpAuditTarget;
use App\Models\Campaign;
use App\Models\CampaignParticipant;
use App\Models\City;
use App\Models\DiscordGuildOrganizer;
use App\Models\Event;
use App\Models\EventAnnouncement;
use App\Models\Game;
use App\Models\GameBulletin;
use App\Models\GameParticipant;
use App\Models\GameSystem;
use App\Models\LocalSubscription;
use App\Models\Location;
use App\Models\Review;
use App\Models\SessionZeroConfirmation;
use App\Models\Team;
use App\Models\User;
use App\Models\UserRelationship;
use App\Notifications\Channels\DiscordChannel;
use App\Notifications\Channels\PushChannel;
use App\Notifications\Channels\TaggedMailChannel;
use App\Observers\ActivityLogObserver;
use App\Observers\CampaignObserver;
use App\Observers\CampaignParticipantObserver;
use App\Observers\CityHubCacheObserver;
use App\Observers\EventAnnouncementObserver;
use App\Observers\GameBulletinObserver;
use App\Observers\GameObserver;
use App\Observers\GameParticipantObserver;
use App\Observers\GameSystemLandingObserver;
use App\Observers\IndexNowObserver;
use App\Observers\ReviewObserver;
use App\Observers\SeoModelObserver;
use App\Observers\UserRelationshipObserver;
use App\Policies\Escalated\CannedResponsePolicy;
use App\Policies\Escalated\EscalatedAdminPolicy;
use App\Policies\Escalated\TicketPolicy;
use App\Policies\GameBulletinPolicy;
use App\SEO\BreadcrumbBuilder;
use App\SEO\SeoText;
use App\SEO\WebSiteSchema;
use App\Services\AttendanceService;
use App\Services\CityDirectoryService;
use App\Services\Discord\DiscordWebhookClient;
use App\Services\EscalatedBladeRenderer;
use App\Services\EscalatedRuleEvaluationService;
use App\Services\ICal\ICalFeedRenderer;
use App\Services\PostHogClient;
use App\Services\PostHogFeatureFlag;
use App\Services\PwaEligibilityService;
use App\Services\ReliabilityScoreService;
use App\Services\ScopedRoleService;
use App\Services\WaitlistService;
use App\Support\CacheMetrics;
use App\Support\Livewire\RestoreLocaleUrlDefaults;
use App\Translation\MissingTranslationCollector;
use App\Translation\TrackingTranslator;
use App\View\Components\YouTubeFacade;
use Escalated\Laravel\Contracts\EscalatedUiRenderer;
use Escalated\Laravel\Models\ApiToken;
use Escalated\Laravel\Models\Article;
use Escalated\Laravel\Models\ArticleCategory;
use Escalated\Laravel\Models\AuditLog;
use Escalated\Laravel\Models\Automation;
use Escalated\Laravel\Models\BusinessSchedule;
use Escalated\Laravel\Models\CannedResponse;
use Escalated\Laravel\Models\Contact;
use Escalated\Laravel\Models\CustomField;
use Escalated\Laravel\Models\Department;
use Escalated\Laravel\Models\EscalationRule;
use Escalated\Laravel\Models\Macro;
use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Models\Role;
use Escalated\Laravel\Models\Skill;
use Escalated\Laravel\Models\SlaPolicy;
use Escalated\Laravel\Models\Tag;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Models\TicketStatus;
use Escalated\Laravel\Models\Webhook;
use Escalated\Laravel\Services\EscalationService;
use Filament\Facades\Filament;
use Filament\View\PanelsRenderHook;
use GuzzleHttp\Client;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event as EventFacade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Laravel\Paddle\Cashier;
use Laravel\Paddle\Subscription;
use Livewire\LivewireManager;
use LogicException;
use Minishlink\WebPush\WebPush;
use PostHog\PostHog;
use RalphJSmit\Laravel\SEO\Facades\SEOManager;
use RalphJSmit\Laravel\SEO\Support\AlternateTag;
use RalphJSmit\Laravel\SEO\Support\SEOData;
use RalphJSmit\Laravel\SEO\TagManager;
use SocialiteProviders\Discord\DiscordExtendSocialite;
use SocialiteProviders\Manager\SocialiteWasCalled;
use Spatie\Permission\Events\PermissionAttachedEvent;
use Spatie\Permission\Events\PermissionDetachedEvent;
use Spatie\Permission\Events\RoleAttachedEvent;
use Spatie\Permission\Events\RoleDetachedEvent;
use Spatie\Translatable\Facades\Translatable;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        Cashier::ignoreRoutes();

        // Web Push client singleton — configured from VAPID env vars.
        // Returns null when keys are missing so push code paths degrade
        // gracefully instead of crashing with an ErrorException.
        $this->app->singleton(WebPush::class, function ($app) {
            $publicKey = config('services.vapid.public_key');
            $privateKey = config('services.vapid.private_key');
            $subject = config('services.vapid.subject');

            // The subject is load-bearing too: VAPID::validate() throws on a
            // missing subject, so keys without one would throw at container
            // resolution — turning the documented graceful degradation into a
            // delivery outage for every notification send. Guard it like the keys.
            if ($publicKey === null || $publicKey === '' || $privateKey === null || $privateKey === '' || $subject === null || $subject === '') {
                Log::warning('VAPID keys not configured, push notifications disabled');

                return null;
            }

            // web-push v11 dropped its constructor timeout parameter — timeouts
            // are configured on the PSR-18 client instead. Keep the 10s POST
            // timeout (was the library's 30s default): a silently-hanging push
            // endpoint otherwise stalls the queued notification job and delays
            // zombie-endpoint cleanup 3×.
            return new WebPush([
                'VAPID' => [
                    'subject' => $subject,
                    'publicKey' => $publicKey,
                    'privateKey' => $privateKey,
                ],
            ], [], new Client(['timeout' => 10]));
        });

        // Missing translation tracking — only in local env
        $this->app->singleton(MissingTranslationCollector::class);

        // Discord DM REST client — explicit binding so the container resolves it
        // as a dependency of DiscordChannel (whose constructor param is nullable
        // with a null default). Without this, Laravel's resolveClass() sees the
        // default, skips auto-resolution, and DiscordChannel::$client is always
        // null — silently killing every Discord DM delivery with a misleading
        // 'bot_token_missing' skip.
        $this->app->singleton(DiscordWebhookClient::class);

        // D284 mail attribution (M080/S03): resolve the framework mail channel
        // as TaggedMailChannel, which stamps every notification mail with a
        // roundup_category metadata tag that resend/resend-laravel forwards to
        // the Resend API send's tags array — the per-category attribution the
        // Resend engagement webhooks count.
        $this->app->bind(MailChannel::class, TaggedMailChannel::class);

        $this->app->singleton(ReliabilityScoreService::class);

        $this->app->singleton(WaitlistService::class);

        $this->app->singleton(AttendanceService::class);

        // iCal feed renderer — pure mapping of the feed window onto the
        // shared IcsBuilder (METHOD:PUBLISH; D287/T02). Singleton: stateless
        // and reused across requests.
        $this->app->singleton(ICalFeedRenderer::class);

        // Escalated customer portal: use Blade renderer instead of default Inertia.
        $this->app->singleton(EscalatedUiRenderer::class, EscalatedBladeRenderer::class);

        // Escalated rule evaluation, scheduled every five minutes, with the
        // requester eager-loaded (see EscalatedRuleEvaluationService).
        $this->app->bind(EscalationService::class, EscalatedRuleEvaluationService::class);

        // Request-scoped ops audit target (M079/S04): ops tools record the
        // entity they operate on; McpAuthentication drains it into the
        // mcp_calls row. Scoped + cleared per request so no state leaks
        // across requests on long-lived workers.
        $this->app->scoped(McpAuditTarget::class);

        // Centralized PostHog SDK wrapper — single point for enabled checks and SDK delegation.
        $this->app->singleton(PostHogClient::class);

        // Feature flag evaluation — singleton so per-request static cache is shared.
        // Clear the static cache at request end so long-running processes
        // (Octane, queue workers) don't serve stale flag decisions.
        $this->app->singleton(PostHogFeatureFlag::class);
        $this->app->terminating(function () {
            try {
                app(PostHogFeatureFlag::class)->clearCache();
            } catch (\Throwable) {
                // Graceful — tests may mock the singleton without clearCache expectations
            }
        });

        $this->app->extend('translator', function ($translator, $app) {
            if (! $app->environment('local')) {
                return $translator;
            }

            $tracking = new TrackingTranslator(
                $translator->getLoader(),
                $translator->getLocale(),
            );
            $tracking->setFallback($translator->getFallback());

            return $tracking;
        });

        // Livewire wires its component hooks once, inside LivewireServiceProvider::boot(),
        // and app providers boot AFTER package providers: a hook registered in boot() is
        // never called. Register time is the only place this one is heard.
        $this->app->make(LivewireManager::class)->componentHook(RestoreLocaleUrlDefaults::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Explicit alias for the video facade component: its tag <x-youtube-facade>
        // does NOT studly-round-trip to the class name (Str::studly makes
        // 'YoutubeFacade', the class is 'YouTubeFacade'), so Blade's guess
        // misses and falls back to an anonymous component — which worked on
        // macOS (case-insensitive autoload) but 500'd on production Linux.
        // Registration resolves the tag deterministically everywhere.
        // Convention: kebab-case tags must studly-round-trip their class name
        // (x-distance-display ↔ DistanceDisplay); register an alias only for
        // brand-cased exceptions like this one.
        Blade::component('youtube-facade', YouTubeFacade::class);

        // Strict Eloquent in every non-production environment (Laravel
        // best-practices skill: "Prevent Lazy Loading in Development").
        // Throws on lazy-loaded relationships (N+1 detection), accesses of
        // missing attributes, and silently discarded attributes — surfacing
        // these as loud failures in dev and CI instead of silent bugs.
        // Production is exempt: strict mode throws exceptions and must never
        // take a live request down over a query-shape flaw.
        Model::shouldBeStrict(! $this->app->isProduction());

        // Paddle billing degrades, it does not block. A production deployment
        // without PADDLE_WEBHOOK_SECRET (billing not yet rolled out, or the
        // secret simply absent) boots and serves normally — Cashier skips
        // VerifyWebhookSignature in that state, so EnsurePaddleWebhookConfigured
        // refuses /paddle/webhook instead of letting unverified payloads
        // through. The warning keeps the gap visible in the logs; the
        // invariant is enforced by composer invariants (INV-8).
        if ($this->app->isProduction() && ! filled(config('cashier.webhook_secret'))) {
            Log::warning('Paddle billing unconfigured: /paddle/webhook refuses traffic until PADDLE_WEBHOOK_SECRET is set.');
        }

        // Dev-only tooling (demo seeding/teardown, PostHog test events) never
        // registers in production: the commands disappear from `artisan list`,
        // so the old --force-in-production bypass and its blast radius become
        // unreachable by construction. (DropDemoDomainMail below remains as
        // defense-in-depth for non-production environments.)
        if (! $this->app->isProduction()) {
            $this->commands([
                CwvDemoSeedCommand::class,
                DemoSeedCommand::class,
                DemoTeardownCommand::class,
                NotificationsPushTestCommand::class,
                PostHogTestEvent::class,
            ]);
        }

        // PWA install-prompt eligibility is resolved in PHP once per layout
        // render (view composer), not via service location inside Blade.
        View::composer('layouts.app', function ($view): void {
            $user = Auth::user();

            $view->with('pwaEligible', $user !== null
                ? app(PwaEligibilityService::class)->isEligible($user)->eligible
                : false);
        });

        // Site-header city pill data (menu revamp): the qualifying-hub list
        // the popover renders. qualifyingCities() resolves each hub through
        // its own 15-min cache; the header renders on every public page, so
        // the whole list rides one short shared cache entry instead of N
        // per-request cache hits. Empty list (fresh install) is fine — the
        // popover still offers the city-hubs index link.
        View::composer(['components.site-header', 'components.site-header.city-menu'], function ($view): void {
            // Cache a scalar projection, never the DTO objects: shared cache
            // payloads should not carry class graphs across processes
            // (unserialize fragility), and the popover only needs three
            // fields per row anyway.
            $composerCities = fn (): array => app(CityDirectoryService::class)
                ->qualifyingCities()
                ->sortByDesc(fn (CitySummary $city): int => $city->featured ? 1 : 0)
                ->take(6)
                ->values()
                ->map(fn (CitySummary $city): array => [
                    'slug' => $city->slug,
                    'city' => $city->city,
                    // Names per language travel along: the list is cached across
                    // locales, so the reader's language is chosen in the view (D390).
                    'names' => $city->names,
                    'featured' => $city->featured,
                ])
                ->all();

            $cities = Cache::remember('site-header:cities', now()->addMinutes(10), $composerCities);

            $view->with('navCities', $cities);
        });

        // Admin panel supplement stylesheet.
        // Filament's precompiled theme lacks the plain Tailwind utilities (h-12,
        // h-3.5, space-y-*, ...) used by the escalated-dev Livewire components, so
        // icons inside TicketConversation/SatisfactionRating inflated to fill their
        // containers. This supplement is built from resources/css/filament/admin.css
        // (which @source's the escalated vendor views) and loaded ALONGSIDE the
        // default Filament theme via a head render hook. It also carries the ticket
        // detail header/content layout overrides.
        Filament::registerRenderHook(
            PanelsRenderHook::HEAD_END,
            fn (): string => '<link rel="stylesheet" href="'
                .Vite::asset('resources/css/filament/admin.css')
                .'">',
        );

        // Spatie translatable fallback — any available locale if the requested one is missing
        Translatable::fallback(
            fallbackLocale: 'en',
            fallbackAny: true,
        );

        // Register the Discord OAuth2 provider with Socialite.
        // socialiteproviders/manager fires SocialiteWasCalled on app->booted();
        // the listener extends the Socialite factory so `Socialite::driver('discord')`
        // resolves to our Discord provider (identify+email scopes per D-1).
        EventFacade::listen(SocialiteWasCalled::class, DiscordExtendSocialite::class);

        // Escalated ticket event listeners for game system requests:
        // wired by event auto-discovery (each listener's handle()
        // type-hint is the registration) — never re-registered
        // explicitly here, or every ticket event would run the listener
        // twice (cf. the BadgePipeline fix).

        // Badge engine award pipeline (M069, spec §2.2): wired by event
        // auto-discovery — BadgePipeline::handle()'s MembershipActivated
        // type-hint is the registration. Deliberately NOT registered
        // explicitly here: the base EventServiceProvider ships with
        // discovery enabled, so an explicit listen() would queue every
        // pipeline run twice (MembershipBadgePipelineTest pins single
        // registration). MembershipEnded deliberately has NO badge
        // listener — lapses are sweep-owned and quiet (spec §4).

        // Role/permission mutations must invalidate ScopedRoleService's
        // per-request memo (WeakMap on the User instance) so a role granted
        // or revoked mid-request takes effect on the next check.
        EventFacade::listen(RoleAttachedEvent::class, fn () => ScopedRoleService::flushMemo());
        EventFacade::listen(RoleDetachedEvent::class, fn () => ScopedRoleService::flushMemo());
        EventFacade::listen(PermissionAttachedEvent::class, fn () => ScopedRoleService::flushMemo());
        EventFacade::listen(PermissionDetachedEvent::class, fn () => ScopedRoleService::flushMemo());

        // ── Event listeners ─────────────────────────────────
        // Listeners with a handle(EventType) signature are registered by
        // Laravel's event auto-discovery (EventServiceProvider::
        // $shouldDiscoverEvents) — NEVER re-register them explicitly here
        // or every event runs the listener twice (the 18c0cf96 lesson;
        // pinned by ListenerRegistrationTest). The blocks below document
        // each discovered listener's purpose:
        //
        // - DropDemoDomainMail (MessageSending): safety net — never deliver
        //   to synthetic/demo (RFC 2606) email domains; fires on every send
        //   path (queue, scheduler, web) so DemoSeedCommand data cannot leak
        //   into a live mailer.
        // - TagProjectMail (MessageSending): stamps the shared-Mailpit X-Tags
        //   project header (mail.project_tag, M080/S06) on every outgoing
        //   message when configured; unset in prod so it never rides Resend.
        //   Like DropDemoDomainMail it must never halt the listener chain —
        //   it always returns null (until()'s first non-null return wins).
        // - SuppressAutomatedTicketStatusNotifications (NotificationSending):
        //   suppresses customer-facing "Status Updated" notifications when a
        //   ticket status change was system-initiated (no human causer);
        //   human-initiated changes still notify normally.
        // - RecordUserSignIn (Login): the login/return-visit signal for
        //   retention analytics — every authentication path (credentials,
        //   OAuth, signup-context, remember-me); see the listener for the
        //   consent/privacy design.
        // - LogNotificationDelivery (NotificationSent | NotificationFailed):
        //   per-channel delivery observability on the queue worker — a
        //   uniform delivery record across database/mail/push/discord.
        // - LogMailMessageSent (MessageSent): outgoing mail handoff record;
        //   retains the assigned Message-ID so inbound Resend
        //   delivery/bounce/complaint webhooks join back to the exact
        //   message (M061).

        // Scheduled-work outcome observability (M068): the scheduler fires
        // these framework events from schedule:work; RecordScheduledTaskRun
        // persists each dispatch's outcome (status, runtime, error) so the
        // admin Scheduled Tasks page can show last-run status, duration,
        // and missed-run detection without log access.
        EventFacade::listen(ScheduledTaskStarting::class, [RecordScheduledTaskRun::class, 'starting']);
        EventFacade::listen(ScheduledTaskFinished::class, [RecordScheduledTaskRun::class, 'finished']);
        EventFacade::listen(ScheduledTaskFailed::class, [RecordScheduledTaskRun::class, 'failed']);
        EventFacade::listen(ScheduledTaskSkipped::class, [RecordScheduledTaskRun::class, 'skipped']);
        EventFacade::listen(ScheduledBackgroundTaskFinished::class, [RecordScheduledTaskRun::class, 'backgroundFinished']);

        // Escalated helpdesk authorization gates
        // escalated-admin: full Escalated admin (settings, roles, webhooks, etc.)
        Gate::define('escalated-admin', fn ($user) => $user->hasRole('Platform Admin'));
        // escalated-agent: ticket agent (manage tickets, canned responses, macros)
        Gate::define('escalated-agent', fn ($user) => $user->hasRole('Platform Admin') || $user->hasRole('Service Admin'));

        // Escalated model policies — override vendor defaults for RBAC.
        // Agent resources (tickets): escalated-agent gate (Platform Admin + Service Admin)
        Gate::policy(Ticket::class, TicketPolicy::class);

        // Game bulletin policy — not auto-discovered because create() takes Game, not GameBulletin
        Gate::policy(GameBulletin::class, GameBulletinPolicy::class);
        // All admin-only resources use the same EscalatedAdminPolicy
        // (vendor policies for Department/Tag/SlaPolicy/EscalationRule use Gate::allows()
        // which doesn't work with Gate::forUser() in test contexts)
        Gate::policy(Department::class, EscalatedAdminPolicy::class);
        Gate::policy(Tag::class, EscalatedAdminPolicy::class);
        Gate::policy(SlaPolicy::class, EscalatedAdminPolicy::class);
        Gate::policy(EscalationRule::class, EscalatedAdminPolicy::class);
        Gate::policy(CannedResponse::class, CannedResponsePolicy::class);
        // Resources with no vendor policy — use generic admin-only policy
        Gate::policy(Macro::class, EscalatedAdminPolicy::class);
        Gate::policy(ApiToken::class, EscalatedAdminPolicy::class);
        Gate::policy(Automation::class, EscalatedAdminPolicy::class);
        Gate::policy(Webhook::class, EscalatedAdminPolicy::class);
        Gate::policy(Role::class, EscalatedAdminPolicy::class);
        Gate::policy(TicketStatus::class, EscalatedAdminPolicy::class);
        Gate::policy(Skill::class, EscalatedAdminPolicy::class);
        Gate::policy(CustomField::class, EscalatedAdminPolicy::class);
        Gate::policy(BusinessSchedule::class, EscalatedAdminPolicy::class);
        Gate::policy(Article::class, EscalatedAdminPolicy::class);
        Gate::policy(ArticleCategory::class, EscalatedAdminPolicy::class);
        Gate::policy(AuditLog::class, EscalatedAdminPolicy::class);

        // Feature flag Blade directives
        // Blade::if creates @featureFlag / @else / @endfeatureFlag automatically.
        // Closing tags @endfeatureFlag and @endfeatureFlagVariant are auto-generated.
        Blade::if('featureFlag', fn (string $key) => app(PostHogFeatureFlag::class)->isOn($key));

        Blade::if('featureFlagVariant', fn (string $key, string $variant) => app(PostHogFeatureFlag::class)->getVariant($key) === $variant);

        // PostHog PHP SDK — initialize when API key is configured
        $apiKey = config('posthog.api_key');
        if (filter_var(config('posthog.enabled', true), FILTER_VALIDATE_BOOLEAN) && is_string($apiKey)) {
            $host = config('posthog.host', 'https://eu.i.posthog.com');
            PostHog::init(
                $apiKey,
                [
                    'host' => is_string($host) ? $host : 'https://eu.i.posthog.com',
                    // Bound the SDK's shutdown flush. The default 10s cURL
                    // timeout lets a PostHog outage pin FPM workers (and queue
                    // workers — see the Queue::looping flush below) long after
                    // the response is sent. Analytics is best-effort.
                    'timeout' => 1500,
                ],
            );

            // Deterministic, guarded flush at request end instead of relying on
            // SDK destructor timing, with the short timeout above applied.
            $this->app->terminating(function (): void {
                try {
                    PostHog::flush();
                } catch (\Throwable) {
                    // Best-effort telemetry — never fail the response.
                }
            });

            // Long-running queue workers never destruct the SDK client, so
            // buffered events would flush inline mid-job (or be lost at worker
            // restart). Flush at every idle loop boundary instead. Workers also
            // never fire HTTP terminating callbacks, so the PostHogFeatureFlag
            // per-instance cache must be cleared on the same boundary or its
            // first flag decision would stick for the worker's lifetime.
            Queue::looping(function (): void {
                try {
                    PostHog::flush();
                    app(PostHogFeatureFlag::class)->clearCache();
                } catch (\Throwable) {
                    // Best-effort telemetry/caching — never break the worker loop.
                }
            });
        }
        // SEO: inject locale alternates (en/de/x-default) and canonical URL on every page
        // Bind TagManager as a singleton so seo()->for($model) in components persists to {!! seo() !!} in layout
        $this->app->singleton(TagManager::class);
        SEOManager::SEODataTransformer(function (SEOData $SEOData): SEOData {
            // SERP text bounds and hygiene (SeoTextTest): the package has
            // already appended the title suffix and filled defaults by the
            // time transformers run, so these limits cover the final tags —
            // generated metadata, curated overrides, and lang-file copy alike.
            $SEOData->title = SeoText::title($SEOData->title);

            if (is_string($SEOData->openGraphTitle)) {
                $SEOData->openGraphTitle = SeoText::title($SEOData->openGraphTitle);
            }

            if (is_string($SEOData->description)) {
                $SEOData->description = SeoText::description($SEOData->description);
            }

            // Canonical URL — derive from config to respect scheme/host behind proxies
            if ($SEOData->canonical_url === null) {
                $SEOData->canonical_url = URL::to(request()->path());
            }

            // Locale alternates for hreflang tags
            if ($SEOData->alternates === null) {
                $currentPath = request()->path();
                $segments = explode('/', $currentPath);
                // Strip the locale prefix from the path
                $pathWithoutLocale = implode('/', array_slice($segments, 1));

                $locales = config('app.available_locales', ['en']);
                if (! is_array($locales)) {
                    $locales = ['en'];
                }
                $defaultLocale = is_string($locales[0] ?? null) ? $locales[0] : 'en';

                $alternates = [];
                foreach ($locales as $locale) {
                    if (is_string($locale)) {
                        $alternates[] = new AlternateTag($locale, url("{$locale}/{$pathWithoutLocale}"));
                    }
                }
                $alternates[] = new AlternateTag('x-default', url("{$defaultLocale}/{$pathWithoutLocale}"));

                $SEOData->alternates = $alternates;
            }

            // BreadcrumbList JSON-LD — automatically injected on all pages
            $breadcrumbCollection = app(BreadcrumbBuilder::class)->buildSchemaCollection($SEOData->title);
            if ($SEOData->schema === null) {
                $SEOData->schema = $breadcrumbCollection;
            } else {
                // Merge breadcrumb markup into existing schema collection
                foreach ($breadcrumbCollection->markup as $class => $builders) {
                    $SEOData->schema->markup[$class] = $builders;
                }
            }

            // WebSite + SearchAction JSON-LD — automatically injected on all
            // pages (same choke point as BreadcrumbList): the sitewide site
            // identity + server-rendered search-surface advertisement for
            // search engines and AI agents (see WebSiteSchema for the honesty
            // contract on the SearchAction target).
            $SEOData->schema->markup[WebSiteSchema::class][] = fn (WebSiteSchema $s) => $s;

            return $SEOData;
        });

        // API rate limiter — used by throttle:api middleware on routes/api.php
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()->id ?? $request->ip());
        });

        // Short link rate limiter — 30 requests/minute per IP to prevent abuse
        RateLimiter::for('short-link', function (Request $request) {
            return Limit::perMinute(30)->by($request->ip());
        });

        // Timezone beacon rate limiter (R089) — the client only POSTs when the
        // detected zone changed, but a corrupted localStorage/cookie pair must
        // not turn page loads into a write storm. Generous per-user ceiling.
        RateLimiter::for('timezone-beacon', function (Request $request) {
            return Limit::perMinute(10)->by($request->user()->id ?? $request->ip());
        });

        // Auth-lookup limiter (combined sign-in page) — the identifier-first
        // branch endpoint answers whether an email is known. That answer is
        // account-existence data, so the budget is deliberately tight and
        // keyed by IP+email (10/min) with a lower per-IP ceiling (30/min)
        // for spread probes. Enumeration exposure equals the register form's
        // unique:users validation (accepted D00x decision); this keeps it
        // non-harvestable.
        RateLimiter::for('auth-lookup', function (Request $request) {
            $rawEmail = $request->input('email', '');
            $email = is_string($rawEmail) ? $rawEmail : '';

            return [
                Limit::perMinute(10)->by('lookup:'.sha1(($request->ip() ?? 'unknown').'|'.strtolower($email))),
                Limit::perMinute(30)->by('lookup-ip:'.$request->ip()),
            ];
        });

        // Client runtime-error beacon limiter — the error beacon is
        // consent-independent and guest-accessible, so the budget falls back
        // to per-IP (the timezone beacon is per-user because it only ever
        // fires for signed-in members). Tight ceiling: a crashed page sends
        // at most 5 reports/min client-side; this stops a corrupted client
        // or an attacker from flooding the error log.
        RateLimiter::for('client-errors', function (Request $request) {
            return Limit::perMinute(10)->by($request->user()->id ?? $request->ip());
        });

        // MCP agent surface limiter (M079/S01/T03): per-consumer read and
        // write buckets keyed on the mcp_clients uuid. McpAuthentication
        // applies it manually AFTER auth resolves the consumer (order:
        // auth → rate limit → dispatch) and sets the resolved client + the
        // request's bucket suffix as request attributes; the Limit pair is
        // derived from the client's rate_limit_tier here.
        RateLimiter::for('mcp', fn (Request $request): array => McpAuthentication::limitsFor($request));

        // Register custom notification channels
        Notification::extend('push', function ($app) {
            return $app->make(PushChannel::class);
        });

        // Discord DM channel (D118) — mirrors PushChannel registration.
        // The container resolves DiscordWebhookClient from its own
        // configuration (no explicit binding needed: its constructor reads
        // services.discord.* via config()). DiscordChannel tolerates a null
        // client (graceful no-op) when Discord is unconfigured.
        Notification::extend('discord', function ($app) {
            return $app->make(DiscordChannel::class);
        });

        // Framework auth mails — branded, locale-aware replacements for the
        // stock English VerifyEmail / ResetPassword notifications (66-02/T05).
        // Laravel's NotificationSender wraps each send in the notifiable's
        // preferredLocale() (User implements HasLocalePreference), so the
        // __() calls inside these callbacks resolve in the recipient's locale.
        // MailMessage markdown renderers produce both HTML and plain-text
        // parts, mirroring every other app mail. The framework signature
        // types the notifiable as mixed; these callbacks only serve User —
        // a non-User notifiable is a wiring bug that fails loudly here
        // instead of degrading the mail.
        VerifyEmail::toMailUsing(function (mixed $notifiable, string $verificationUrl): MailMessage {
            if (! $notifiable instanceof User) {
                throw new LogicException(sprintf(
                    'VerifyEmail branded mail callback expects an App\\Models\\User notifiable, got %s.',
                    get_debug_type($notifiable),
                ));
            }

            return (new MailMessage)
                ->subject(__('emails.subject_verify_email', [
                    'brand' => is_string($brand = config('company.display_name')) ? $brand : '',
                ]))
                ->greeting(__('common.field_hey_name', ['name' => $notifiable->name ?? $notifiable->email]))
                ->line(__('emails.content_verify_email_intro'))
                ->action(__('emails.field_verify_email_address'), $verificationUrl)
                ->line(__('emails.content_verify_email_no_action'));
        });

        ResetPassword::toMailUsing(function (mixed $notifiable, string $token): MailMessage {
            if (! $notifiable instanceof User) {
                throw new LogicException(sprintf(
                    'ResetPassword branded mail callback expects an App\\Models\\User notifiable, got %s.',
                    get_debug_type($notifiable),
                ));
            }

            // Explicit locale: the reset link targets the recipient's preferred
            // locale, independent of the ambient request locale.
            $locale = $notifiable->preferredLocale() ?? app()->getLocale();
            $passwordBroker = is_string($broker = config('auth.defaults.passwords')) ? $broker : 'users';
            $rawExpire = config("auth.passwords.{$passwordBroker}.expire", 60);
            $expireMinutes = is_numeric($rawExpire) ? (int) $rawExpire : 60;

            return (new MailMessage)
                ->subject(__('emails.subject_reset_password', [
                    'brand' => is_string($brand = config('company.display_name')) ? $brand : '',
                ]))
                ->greeting(__('common.field_hey_name', ['name' => $notifiable->name ?? $notifiable->email]))
                ->line(__('emails.content_reset_password_intro'))
                ->action(__('auth.field_reset_password'), route('password.reset', [
                    'token' => $token,
                    'email' => $notifiable->getEmailForPasswordReset(),
                    'locale' => $locale,
                ]))
                ->line(__('emails.content_reset_password_expires', [
                    'count' => $expireMinutes,
                ]))
                ->line(__('emails.content_reset_password_no_action'));
        });

        // Persist missing translation log on request termination
        if ($this->app->environment('local')) {
            $this->app->terminating(function () {
                $this->app->make(MissingTranslationCollector::class)->persist();
            });
        }

        // Enforced morph map (D170): every model that can appear as a
        // polymorphic target has a stable, permanent alias. These strings
        // are a public data contract — never rename an alias once shipped.
        // enforcement (vs the previous partial morphMap) makes writing an
        // unmapped morph target throw at runtime, so a new morph relation
        // without an alias fails loudly instead of silently storing an
        // FQCN that splits the dataset.
        //
        // The old "User and Location must stay unmapped" prohibition existed
        // only because aliasing without migrating stored rows orphans
        // ticket/review data (new rows alias, old rows FQCN, queries miss).
        // The 2026_10_09_migrate_morph_types_to_aliases migration converts
        // every stored FQCN to its alias atomically with this map, which
        // dissolves that blocker. Raw *_type reads/writes must use
        // getMorphClass()/whereMorphedTo (INV-11 pins the writers).
        Relation::enforceMorphMap([
            'campaign' => Campaign::class,
            // Escalated support-desk contact (1.9.1 ticket accounts): the
            // venue-claim flow links tickets to an escalated Contact account,
            // which writes account_type through getMorphClass() — strict
            // morph-map enforcement needs an alias or it throws. No stored
            // rows predate the alias (the account columns are new).
            'escalated_contact' => Contact::class,
            // Attachment owners: an attachment belongs to one of escalated's
            // own Ticket or Reply models, and the unedited package names the
            // owner through getMorphClass() when it stores an attachment and
            // when it eager-loads them. Without these aliases that call
            // throws here. An owner recorded before the map was enforced is
            // named by class instead; the migration that restores attachable_id
            // (2026_12_24_231758) renames those rows to the aliases.
            'escalated_reply' => Reply::class,
            'escalated_ticket' => Ticket::class,
            // Badge evidence alias (M069 S05, D170/D209): the guild_linked
            // pointer at a DiscordGuildOrganizer opt-in row. Badge evidence
            // is the only morph use — no stored FQCN rows exist.
            'discord_guild_organizer' => DiscordGuildOrganizer::class,
            'event' => Event::class,
            'event_announcement' => EventAnnouncement::class,
            'game' => Game::class,
            'game_participant' => GameParticipant::class,
            'game_system' => GameSystem::class,
            // Badge evidence alias (M069, D170): the local subscription
            // row that justifies a supporting_member award. Badge
            // evidence is the only morph use — no stored FQCN rows exist.
            // (The Cashier 'subscription' alias below is map completeness
            // only: its bigint key cannot be a badge evidence pointer —
            // badge_user.evidence_id is a native uuid column, and
            // SupportingMemberEvaluator deliberately carries null evidence
            // for Cashier-anchored tenure.)
            'local_subscription' => LocalSubscription::class,
            'location' => Location::class,
            'review' => Review::class,
            // Badge evidence alias (M070/S04, D189): the chartered badge's
            // evidence pointer at a charter's role=gm confirmation row
            // (uuid-keyed — fits badge_user.evidence_id's native uuid
            // column, MEM1277). Badge evidence is the only morph use — no
            // stored FQCN rows exist.
            'session_zero_confirmation' => SessionZeroConfirmation::class,
            'subscription' => Subscription::class,
            'team' => Team::class,
            'user' => User::class,
            'user_relationship' => UserRelationship::class,
        ]);

        Review::observe(ReviewObserver::class);

        // Landing-cache invalidation (see GameSystemLandingObserver).
        Game::observe(GameSystemLandingObserver::class);
        GameSystem::observe(GameSystemLandingObserver::class);

        // App-scoped cache effectiveness (see App\Support\CacheMetrics):
        // server-global keyspace counters are dominated by queue-worker
        // sentinels and other tenants on the shared Redis instance.
        EventFacade::listen(CacheHit::class, fn ($event) => CacheMetrics::record($event->key, true));
        EventFacade::listen(CacheMissed::class, fn ($event) => CacheMetrics::record($event->key, false));

        // Dashboard cache invalidation observers
        Game::observe(GameObserver::class);
        Campaign::observe(CampaignObserver::class);
        GameParticipant::observe(GameParticipantObserver::class);
        CampaignParticipant::observe(CampaignParticipantObserver::class);
        GameBulletin::observe(GameBulletinObserver::class);
        EventAnnouncement::observe(EventAnnouncementObserver::class);
        UserRelationship::observe(UserRelationshipObserver::class);

        // SEO sitemap cache invalidation observer
        $seoObserver = $this->app->make(SeoModelObserver::class);
        GameSystem::observe($seoObserver);
        Event::observe($seoObserver);
        Game::observe($seoObserver);
        Campaign::observe($seoObserver);
        Team::observe($seoObserver);
        User::observe($seoObserver);

        // IndexNow announcements on the sitemap-relevant entities (SEO
        // 2026-10-15): parked + coalesced by IndexNowService; the whole
        // pipeline no-ops until INDEXNOW_KEY is configured per environment.
        $indexNowObserver = $this->app->make(IndexNowObserver::class);
        GameSystem::observe($indexNowObserver);
        Event::observe($indexNowObserver);
        Game::observe($indexNowObserver);
        Campaign::observe($indexNowObserver);
        User::observe($indexNowObserver);
        Location::observe($indexNowObserver);
        City::observe($indexNowObserver);

        // City hub cache invalidation (M062/62-03): Game/Event/Location saves
        // can move a city's qualifying counts — flush the affected city
        // summary caches plus the cities sitemap and index. City (62-04):
        // curated-row writes (feature/hide/intro/region/disambiguation)
        // ride the same observer so every write path — Filament save,
        // DeleteAction, future code — flushes in one place (MEM1026).
        $cityObserver = $this->app->make(CityHubCacheObserver::class);
        Game::observe($cityObserver);
        Event::observe($cityObserver);
        Location::observe($cityObserver);
        City::observe($cityObserver);

        // Activity logging observers — resilient, never block primary actions
        $activityObserver = $this->app->make(ActivityLogObserver::class);
        Game::observe($activityObserver);
        Campaign::observe($activityObserver);
        GameParticipant::observe($activityObserver);
        Review::observe($activityObserver);
        UserRelationship::observe($activityObserver);
    }
}
