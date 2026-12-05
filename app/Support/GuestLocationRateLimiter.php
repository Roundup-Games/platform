<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The per-session/IP budgets for browser-reported coarse locations (MEDIUM-4).
 *
 * Three surfaces accept a position the browser vouches for, and all of them
 * take a geohash-5 cell and nothing finer: the guest browse bridge
 * (HasGuestLocation, a cell that becomes the centre proximity ranking runs
 * from), the home-area cell bridge (AreaPicker, a cell that drives an
 * upstream lookup), and the typed browse city (HasGuestLocation::searchCity,
 * which drives an upstream lookup whenever the registry does not know the
 * text). The two cell bridges draw on ONE budget — the key is the session and
 * the IP, not the component — so a client cannot double its allowance by
 * alternating surfaces, and neither surface can be driven upstream at will.
 *
 * Combined with the 5 km distance grid snap, this caps brute-force
 * trilateration yield at ≥5 km of uncertainty regardless of how many
 * spoofed cells an attacker slow-rolls under the limit — and a cell is
 * already kilometres wide, so the vantage points themselves are coarse.
 *
 * The typed city has a budget of its own. It is counted whether or not the
 * registry answers: what a lookup costs is not known before it runs, and a
 * request that waits for a geocoder slot holds its worker for up to three
 * seconds. Ten a minute is more than a person types, and less than a script
 * needs to hold the geocoder's one-request-a-second allowance (GeocodingService)
 * — without it, one guest could leave every new member without a suggested
 * hub. It is separate from the cell budget on purpose: a visitor who browses
 * several pages replays the cached cell on each (each replay spends one unit
 * of the cell budget), and that must not cost them their city searches.
 */
final class GuestLocationRateLimiter
{
    /** Per-session/IP cell-update cap (updates). */
    public const MAX_ATTEMPTS = 10;

    /** Per-session/IP cell-update window (seconds). */
    public const DECAY_SECONDS = 60;

    /** Per-session/IP typed-city search cap (searches). */
    public const SEARCH_MAX_ATTEMPTS = 10;

    /** Per-session/IP typed-city search window (seconds). */
    public const SEARCH_DECAY_SECONDS = 60;

    /**
     * Whether a cell update must be ABORTED — silently retain the last
     * accepted value. On a hit, logs at info level with a sha256 IP hash
     * (never the raw IP) so brute-force attempts are observable in
     * monitoring without storing PII.
     */
    public static function tooManyUpdates(string $source): bool
    {
        return self::exceeded(self::key(), self::MAX_ATTEMPTS, self::DECAY_SECONDS, 'guest_location.rate_limited', $source);
    }

    /**
     * Whether a typed browse city must be refused before anything is looked
     * up. Logged like a refused cell update.
     */
    public static function tooManySearches(string $source): bool
    {
        return self::exceeded(self::searchKey(), self::SEARCH_MAX_ATTEMPTS, self::SEARCH_DECAY_SECONDS, 'guest_location.search_rate_limited', $source);
    }

    /**
     * Scoped to the session ID AND client IP so the limit follows an
     * attacker across component instances within one session while not
     * colliding with unrelated users sharing a key.
     */
    public static function key(): string
    {
        return self::scopedKey('guest-location-update');
    }

    /** The typed-city budget, scoped like key(). */
    public static function searchKey(): string
    {
        return self::scopedKey('guest-city-search');
    }

    private static function scopedKey(string $budget): string
    {
        $ip = request()->ip() ?? 'cli';

        return $budget.':'.session()->getId().':'.$ip;
    }

    private static function exceeded(string $key, int $maxAttempts, int $decaySeconds, string $logLine, string $source): bool
    {
        if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
            Log::info($logLine, [
                'ip_hash' => hash('sha256', request()->ip() ?? 'cli'),
                'source' => $source,
            ]);

            return true;
        }

        RateLimiter::hit($key, $decaySeconds);

        return false;
    }
}
