<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The per-session/IP budget for browser-reported coarse locations (MEDIUM-4).
 *
 * Two surfaces accept a position the browser vouches for, and both now take
 * a geohash-5 cell and nothing finer: the guest browse bridge
 * (HasGuestLocation, a cell that becomes the centre proximity ranking runs
 * from) and the home-area cell bridge (AreaPicker, a cell that drives an
 * upstream lookup). Both draw on ONE budget — the key is the session and
 * the IP, not the component — so a client cannot double its allowance by
 * alternating surfaces, and neither surface can be driven upstream at will.
 *
 * Combined with the 5 km distance grid snap, this caps brute-force
 * trilateration yield at ≥5 km of uncertainty regardless of how many
 * spoofed cells an attacker slow-rolls under the limit — and a cell is
 * already kilometres wide, so the vantage points themselves are coarse.
 */
final class GuestLocationRateLimiter
{
    /** Per-session/IP update cap (updates). */
    public const MAX_ATTEMPTS = 10;

    /** Per-session/IP update window (seconds). */
    public const DECAY_SECONDS = 60;

    /**
     * Whether the caller must ABORT the update — silently retain the last
     * accepted value. On a hit, logs at info level with a sha256 IP hash
     * (never the raw IP) so brute-force attempts are observable in
     * monitoring without storing PII.
     */
    public static function tooManyUpdates(string $source): bool
    {
        $key = self::key();

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            Log::info('guest_location.rate_limited', [
                'ip_hash' => hash('sha256', request()->ip() ?? 'cli'),
                'source' => $source,
            ]);

            return true;
        }

        RateLimiter::hit($key, self::DECAY_SECONDS);

        return false;
    }

    /**
     * Scoped to the session ID AND client IP so the limit follows an
     * attacker across component instances within one session while not
     * colliding with unrelated users sharing a key.
     */
    public static function key(): string
    {
        $ip = request()->ip() ?? 'cli';

        return 'guest-location-update:'.session()->getId().':'.$ip;
    }
}
