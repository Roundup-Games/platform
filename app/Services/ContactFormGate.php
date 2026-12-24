<?php

namespace App\Services;

use App\Dto\ContactFormSubmission;
use App\Enums\ContactFormVerdict;
use App\Http\Controllers\PageController;
use App\Services\Cloudflare\TurnstileClient;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Bot gate for the public contact form
 * ({@see PageController::submitContact()}).
 *
 * The form is the one unauthenticated way to make the platform act on an
 * address a visitor types in. In December 2026 it was used as one: 25 guest
 * tickets in 12 days against a baseline of 4 to 16 a month, 17 of them on
 * 24 December alone — "Test", from a different fresh gmail address every 5
 * to 20 minutes. That is a script checking that a submission produces mail.
 * The route's per-IP throttle (5 a minute) never saw it, because a script
 * that slow needs one IP.
 *
 * Four gates, cheapest first. The per-mailbox limit is the one that counts
 * here, because addresses are cheaper to rotate than inboxes:
 *
 * - Honeypot: the hidden `website` field came back filled.
 * - Time trap: the form was posted sooner than MIN_FORM_AGE_SECONDS after it
 *   was rendered, or without the field that says when it was rendered.
 * - Per mailbox: more than MAX_SUBMISSIONS_PER_EMAIL_PER_HOUR accepted
 *   submissions from this address in the last hour. The key is the
 *   canonical address ({@see EmailCanonicalizer}), so the dot and "+tag"
 *   variants of one gmail inbox share a budget.
 * - Turnstile: a failed verdict, when Turnstile is configured.
 *
 * The first two answer a submission exactly like an accepted one, so a
 * script cannot tell which defence it tripped; see
 * {@see ContactFormVerdict::isAnsweredLikeSuccess()}.
 */
class ContactFormGate
{
    /** Seconds between the form being rendered and posted that no person beats. */
    public const int MIN_FORM_AGE_SECONDS = 5;

    /** Accepted submissions per mailbox per hour. */
    public const int MAX_SUBMISSIONS_PER_EMAIL_PER_HOUR = 3;

    /** How long an accepted submission counts against the mailbox limit. */
    public const int EMAIL_LIMIT_DECAY_SECONDS = 3600;

    public function __construct(private readonly TurnstileClient $turnstile) {}

    /**
     * Decide whether a submission may become a ticket.
     */
    public function screen(ContactFormSubmission $submission): ContactFormVerdict
    {
        if ($submission->honeypotFilled) {
            Log::info('contact_form.honeypot_tripped', $this->forensics($submission));

            return ContactFormVerdict::Honeypot;
        }

        $formAge = $this->formAgeSeconds($submission);

        if ($formAge === null || $formAge < self::MIN_FORM_AGE_SECONDS) {
            Log::info('contact_form.time_trap_tripped', $this->forensics($submission) + ['form_age_seconds' => $formAge]);

            return ContactFormVerdict::TooFast;
        }

        $limiterKey = $this->mailboxLimiterKey($submission->email);

        if (RateLimiter::tooManyAttempts($limiterKey, self::MAX_SUBMISSIONS_PER_EMAIL_PER_HOUR)) {
            return ContactFormVerdict::RateLimited;
        }

        if ($this->turnstile->isEnabled() && ! $this->turnstile->verify($submission->turnstileToken, $submission->clientIp)) {
            return ContactFormVerdict::BotCheckFailed;
        }

        return ContactFormVerdict::Accepted;
    }

    /**
     * Count an accepted submission against its mailbox's limit.
     *
     * Called once the ticket exists, never for a refused one: a script that
     * fills the honeypot with someone else's address must not spend that
     * person's budget.
     */
    public function recordAcceptance(string $email): void
    {
        RateLimiter::hit($this->mailboxLimiterKey($email), self::EMAIL_LIMIT_DECAY_SECONDS);
    }

    /**
     * Seconds since the form was rendered, or null when the form did not
     * come from a rendered page: no timestamp, or one from the future.
     */
    private function formAgeSeconds(ContactFormSubmission $submission): ?int
    {
        if ($submission->formLoadedAt === null) {
            return null;
        }

        $age = Carbon::now()->getTimestamp() - $submission->formLoadedAt;

        return $age < 0 ? null : $age;
    }

    /**
     * The address is hashed so raw email addresses do not sit in cache keys,
     * which Redis tooling shows in clear.
     */
    private function mailboxLimiterKey(string $email): string
    {
        return 'contact-form:'.hash('sha256', EmailCanonicalizer::canonical($email));
    }

    /**
     * @return array{email: string, ip: string|null, user_agent: string|null}
     */
    private function forensics(ContactFormSubmission $submission): array
    {
        return [
            'email' => $submission->email,
            'ip' => $submission->clientIp,
            'user_agent' => $submission->userAgent === null ? null : mb_substr($submission->userAgent, 0, 255),
        ];
    }
}
