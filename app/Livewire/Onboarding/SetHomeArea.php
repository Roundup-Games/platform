<?php

namespace App\Livewire\Onboarding;

use App\Dto\HomeArea;
use App\Enums\ContentLanguage;
use App\Services\HomeAreaHint;
use App\Services\PostHogAnalytics;
use App\Services\ProfileVisibilityResolver;
use App\Support\DiscordJoinIntent;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * The onboarding page (D353): one skippable screen that asks where the
 * member plays.
 *
 * Everything about choosing an area is the AreaPicker's — it writes
 * through HomeAreaService itself and only tells this page that it did
 * (`area-set`) or that the member moved on (`area-skipped`). In Livewire 4
 * a child's dispatch is relayed through the browser, so each is a second
 * request: nothing set during the first (a flash, the picker's state) can
 * be read here, and what the member holds is read from the row, never
 * taken from the event.
 *
 * Finishing onboarding — by confirming an area or by skipping — is what it
 * has always been once the three retired screens are left out: the
 * preferred language from the locale, the default privacy settings,
 * profile_complete and the profile version, the `onboarding.completed`
 * event, and the hand-offs to a Discord join intent, the intended URL or
 * the dashboard. A skipper holds no area and is asked again on the
 * dashboard (D365).
 */
#[Layout('onboarding.layout')]
class SetHomeArea extends Component
{
    /** Session flag: the area screen was captured this session. */
    private const SESSION_SHOWN_CAPTURED = 'onboarding_area_shown_captured';

    private const EVENT_SHOWN = 'onboarding.area_shown';

    private const EVENT_CONFIRMED = 'onboarding.area_confirmed';

    private const EVENT_REFINED = 'onboarding.area_refined';

    private const EVENT_SKIPPED = 'onboarding.area_skipped';

    private const EVENT_COMPLETED = 'onboarding.completed';

    public function mount(): void
    {
        $user = authenticatedUser();

        if ($user->profile_complete) {
            $this->redirect($this->dashboardUrl());

            return;
        }

        // Onboarding funnel: mark that the area screen was shown. Guarded with
        // a session flag so a page reload or a re-entry within the same session
        // does not inflate the funnel's entry (the posthog_server_identified
        // pattern). The hint is resolved exactly as the picker resolves it on
        // its own mount — no device cell has arrived by then — so the two agree.
        if (session(self::SESSION_SHOWN_CAPTURED) !== true) {
            session([self::SESSION_SHOWN_CAPTURED => true]);

            app(PostHogAnalytics::class)->capture($user, self::EVENT_SHOWN, [
                'hint_source' => app(HomeAreaHint::class)
                    ->resolve(null, $this->countryHeader(), $user->timezone)
                    ->source,
            ]);
        }
    }

    /**
     * The picker wrote an area. The event is the signal only: its precision
     * and source are what the client relays, so what was stored is read from
     * the row instead. With nothing on record the event is not the picker's
     * and finishes nothing — Skip is what a member without an area uses.
     */
    #[On('area-set')]
    public function areaSet(string $precision, string $source, ?string $hintSource): void
    {
        $area = $this->storedArea();

        if ($area === null) {
            return;
        }

        $this->complete($area, $hintSource);
    }

    /**
     * "Skip for now": onboarding finishes and the dashboard asks again. A
     * member who already holds an area (a cut-over import) keeps it.
     */
    #[On('area-skipped')]
    public function areaSkipped(?string $hintSource): void
    {
        $this->complete($this->storedArea(), $hintSource);
    }

    public function render(): View
    {
        return view('livewire.onboarding.set-home-area');
    }

    /**
     * Finish onboarding with whatever area the member holds — none when they
     * skipped.
     */
    private function complete(?HomeArea $area, ?string $hintSource): void
    {
        $user = authenticatedUser();

        // Skip can reach this page twice (a double tap is two relays, and
        // sometimes one request). The first call finished onboarding; a
        // second must not count it again, nor replace the redirect the
        // first one chose.
        if ($user->profile_complete) {
            return;
        }

        $user->update([
            'preferred_language' => match (app()->getLocale()) {
                'de' => ContentLanguage::De,
                default => ContentLanguage::En,
            },
            'privacy_settings' => collect(ProfileVisibilityResolver::FIELDS)
                ->mapWithKeys(fn (string $field): array => [
                    $field => $field === 'location' ? 'everyone' : 'friends',
                ])
                ->all(),
            'profile_complete' => true,
            'profile_version' => ($user->profile_version ?? 0) + 1,
            'profile_updated_at' => now(),
        ]);

        $analytics = app(PostHogAnalytics::class);

        if ($area !== null) {
            $analytics->capture($user, self::EVENT_CONFIRMED, [
                'precision' => $area->precision->value,
                'source' => $area->source,
            ]);

            if ($area->isNeighborhood()) {
                $analytics->capture($user, self::EVENT_REFINED, ['source' => $area->source]);
            }
        } else {
            $analytics->capture($user, self::EVENT_SKIPPED, ['hint_source' => $hintSource]);
        }

        // D365: area_set is the event's only attribute. location_source,
        // provided_phone and provided_gender left with the three screens
        // that collected them.
        $analytics->capture($user, self::EVENT_COMPLETED, ['area_set' => $area !== null]);

        Log::info('Onboarding completed', [
            'user_id' => $user->id,
            'area_set' => $area !== null,
            'city_id' => $area?->city->getKey(),
            'precision' => $area?->precision->value,
            'profile_version' => $user->profile_version,
        ]);

        // M059/S02: honor a Discord join intent. If the member arrived via the
        // "Link Discord to grab your seat" button, onboarding was just the
        // required waypoint — now land them on the game primed to join.
        $intent = app(DiscordJoinIntent::class)->consume(request());

        if ($intent !== null) {
            Log::info('discord_join_intent.redirecting_after_onboarding', [
                'user_id' => $user->id,
                'game_id' => $intent,
            ]);

            $this->redirect(app(DiscordJoinIntent::class)->targetUrl($intent));

            return;
        }

        // Share-link intent: guests who hit the auth wall on a deep link
        // (game/event/profile URL) carry url.intended through sign-up —
        // RegisteredUserController and the OAuth login paths never consume
        // it, so landing them on the original destination closes the loop
        // the combined entrypoint opened. Join intent above still wins:
        // it is the later, more explicit promise.
        $intended = session()->pull('url.intended');

        if (is_string($intended) && $intended !== '') {
            $this->redirect($intended);

            return;
        }

        // Use explicit locale-prefixed redirect instead of redirectRoute('dashboard').
        // Livewire update requests hit /livewire/update (outside the {locale} route group),
        // so URL::defaults is not set by SetLocale and falls back to the fallback locale.
        $this->redirect($this->dashboardUrl());
    }

    /**
     * What the member holds, from the row: the instance this page hydrated
     * can be stale — the picker wrote the area in its own request.
     */
    private function storedArea(): ?HomeArea
    {
        return authenticatedUser()->fresh()?->homeArea();
    }

    /**
     * The ISO country Cloudflare reports for the request, as the registry
     * stores it (alpha-3), or null when absent or unknown — the picker's
     * own input for the same hint.
     */
    private function countryHeader(): ?string
    {
        $header = request()->header('CF-IPCountry');

        return is_string($header) ? HomeAreaHint::country($header) : null;
    }

    private function dashboardUrl(): string
    {
        return '/'.app()->getLocale().'/dashboard';
    }
}
