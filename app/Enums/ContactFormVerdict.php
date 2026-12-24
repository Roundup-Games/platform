<?php

namespace App\Enums;

use LogicException;

/**
 * What the contact form's bot gate decided about one public submission.
 */
enum ContactFormVerdict: string
{
    case Accepted = 'accepted';
    case Honeypot = 'honeypot';
    case TooFast = 'too_fast';
    case RateLimited = 'rate_limited';
    case BotCheckFailed = 'bot_check_failed';

    /**
     * Whether the submission is answered exactly like an accepted one. A
     * script that fills the honeypot or posts faster than a person can type
     * gets the thank-you page and no ticket, and cannot tell which defence
     * it tripped — or that it tripped one at all.
     */
    public function isAnsweredLikeSuccess(): bool
    {
        return $this === self::Honeypot || $this === self::TooFast;
    }

    /**
     * The translation key of the error shown for a refused submission.
     * Asking for one on any other verdict is a programming error.
     */
    public function refusalMessageKey(): string
    {
        return match ($this) {
            self::RateLimited => 'support.error_email_rate_limited',
            self::BotCheckFailed => 'support.error_bot_check_failed',
            default => throw new LogicException("ContactFormVerdict [{$this->value}] is not refused with an error."),
        };
    }
}
