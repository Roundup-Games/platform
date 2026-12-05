<?php

namespace App\Traits;

use App\Services\BrowseLocationResolver;
use App\Services\Geohash;
use App\Support\GuestLocationRateLimiter;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\On;

/**
 * Trait for Livewire components that need the visitor's location.
 *
 * A cell is all this trait ever holds (D352, D360): the browser reduces a
 * device fix to a geohash-5 cell before it sends anything, and a typed city
 * comes back from the server reduced the same way. No precise coordinate is
 * a property — the centre a cell is derived here, on the server, each time
 * it is needed, and is never synced to the browser.
 *
 * Flow:
 *   1. Component mounts → requestGuestLocation() asks the browser for its
 *      cached cell (guest-location.js keeps one per visitor, 30 days).
 *   2. JS dispatches 'guest-location-updated' with { cell, source }.
 *   3. #[On('guest-location-updated')] onGuestLocationUpdated() validates the
 *      cell and adopts it; afterGuestLocationUpdated() runs for the consumer.
 *
 * Two actions every consumer shares, so none of them re-implements them:
 *   - locateMe(): one Geolocation API call, reduced to a cell in the browser.
 *   - searchCity(): typed text → BrowseLocationResolver → a cell + a label,
 *     within the visitor's own per-session budget (GuestLocationRateLimiter).
 *
 * Where the visitor stands for a search is searchOrigin(): the guest cell
 * when there is one, else the logged-in member's home area (D351). A member
 * with an area is never asked for a location the platform already has.
 *
 * Defence-in-depth (MEDIUM-4, M053/S1/T07): every accepted cell update
 * passes through a per-session/IP rate limiter. Combined with the 5 km
 * distance grid-snap, this caps brute-force trilateration yield at ≥5 km of
 * uncertainty regardless of how many spoofed cells an attacker slow-rolls
 * under the limit — and a cell is already kilometres wide.
 */
trait HasGuestLocation
{
    /**
     * The visitor's coarse cell: a geohash-5 cell, or null. The only
     * location the browser ever sends, and the only one it ever holds.
     * Client-settable like every public property, so it is validated again
     * on every read (guestCoordinates()), never trusted.
     */
    public ?string $guestCell = null;

    /** 'browser' for a device fix, 'manual' for a typed city; null without a cell. */
    public ?string $guestLocationSource = null;

    /** The typed city's name, for display only. A device cell has no label. */
    public ?string $guestLocationLabel = null;

    /** The typed-city form field. */
    public ?string $cityQuery = null;

    /**
     * A returning visitor's cached cell, replayed on mount without a prompt.
     *
     * Livewire calls this automatically for every component that uses the
     * trait (mount{TraitName}), so a consumer's own mount() must not call
     * requestGuestLocation() again: every accepted replay spends one unit of
     * the per-session rate-limit budget for the same cell.
     */
    public function mountHasGuestLocation(): void
    {
        $this->requestGuestLocation();
    }

    /**
     * Receive a cell from the browser.
     *
     * An invalid value is ignored before it costs anything: it is never
     * looked up and never spends the rate-limit budget. When throttled the
     * last accepted cell is silently retained (no visible error, so an
     * attacker gets no feedback) and the hit is logged by the limiter.
     */
    #[On('guest-location-updated')]
    public function onGuestLocationUpdated(string $cell, string $source = 'manual'): void
    {
        if (! Geohash::isValidCell($cell)) {
            return;
        }

        if ($this->tooManyGuestLocationUpdates($source)) {
            return;
        }

        // Only a browser fix is ever a home-area hint; anything else a client
        // may send is a search filter.
        $this->adoptCell($cell, $source === 'browser' ? 'browser' : 'manual', null);

        $this->afterGuestLocationUpdated();
    }

    /**
     * Runs after a cell was accepted. Consumers override this — never the
     * listener, whose single #[On] registration and validation live here.
     */
    protected function afterGuestLocationUpdated(): void {}

    /**
     * The centre of the visitor's cell, or null without a valid cell.
     *
     * Coarse by construction: a cell centre identifies a neighbourhood, never
     * a person, and is derived here rather than carried in component state.
     *
     * @return array{lat: float, lng: float}|null
     */
    public function guestCoordinates(): ?array
    {
        if ($this->guestCell === null || ! Geohash::isValidCell($this->guestCell)) {
            return null;
        }

        return Geohash::cellCentre($this->guestCell);
    }

    /**
     * Whether the visitor's cell is set and valid.
     */
    public function hasGuestLocation(): bool
    {
        return $this->guestCoordinates() !== null;
    }

    /**
     * Where the visitor stands for a search: the guest cell when there is
     * one, else the logged-in member's home area, else nothing.
     *
     * @return array{lat: float, lng: float, source: string}|null source is 'browser', 'manual' or 'home'
     */
    public function searchOrigin(): ?array
    {
        $coordinates = $this->guestCoordinates();

        if ($coordinates !== null) {
            return ['lat' => $coordinates['lat'], 'lng' => $coordinates['lng'], 'source' => $this->guestLocationSource ?? 'manual'];
        }

        $home = Auth::user()?->homeCoordinates();

        if ($home !== null) {
            return ['lat' => $home['lat'], 'lng' => $home['lng'], 'source' => 'home'];
        }

        return null;
    }

    /**
     * What to show as the visitor's location: the typed city's name, or
     * null for a device cell — the platform knows no more than the cell, and
     * does not look a name up for it.
     */
    public function guestLocationName(): ?string
    {
        $name = $this->hasGuestLocation() ? trim((string) $this->guestLocationLabel) : '';

        return $name === '' ? null : $name;
    }

    /**
     * Ask the browser for its cached cell, if it has one. Never prompts for
     * a fix: that is locateMe(), on an explicit click.
     */
    public function requestGuestLocation(): void
    {
        $this->js(<<<'JS'
            if (window.GuestLocation) {
                window.GuestLocation.getCachedCell().then(cell => {
                    if (cell) {
                        window.dispatchEvent(new CustomEvent('guest-location-updated', {
                            detail: { cell: cell.cell, source: cell.source }
                        }));
                    }
                });
            }
        JS);
    }

    /**
     * One Geolocation API call, reduced to a cell in the browser before it
     * is sent. What the "use my location" buttons trigger.
     */
    public function locateMe(): void
    {
        $this->js(<<<'JS'
            if (window.GuestLocation) {
                window.GuestLocation.locateAndDispatch();
            }
        JS);
    }

    /**
     * A typed city: resolved to a cell and a label, adopted, and handed to
     * the browser to keep — so the next page replays a cell, never the text.
     */
    public function searchCity(): void
    {
        $this->validate([
            'cityQuery' => 'required|string|min:2|max:200',
        ]);

        // The registry answers most cities from our own index; a text it does not
        // know costs one upstream lookup, and a request waiting for a slot holds
        // its worker for up to three seconds. The visitor's budget is checked
        // before anything is looked up.
        if (GuestLocationRateLimiter::tooManySearches('browse_city')) {
            $this->addError('cityQuery', __('common.error_rate_limit'));

            return;
        }

        try {
            $resolved = app(BrowseLocationResolver::class)->resolve((string) $this->cityQuery);
        } catch (\Throwable) {
            $resolved = null;
        }

        if ($resolved === null) {
            $this->addError('cityQuery', __('location.error_city_not_found'));

            return;
        }

        $this->adoptCell($resolved['cell'], 'manual', $resolved['label']);
        $this->cityQuery = null;

        $cell = json_encode($resolved['cell']);
        $label = json_encode($resolved['label']);

        $this->js(<<<JS
            if (window.GuestLocation) {
                window.GuestLocation.setGuestCell({$cell}, 'manual', {$label});
            }
        JS);

        $this->afterGuestLocationUpdated();
    }

    /**
     * The "clear location" control: forget the guest cell. A member's home
     * area is not forgotten by this — searchOrigin() falls back to it, as it
     * does for every member. Consumers that hold state around the location
     * (paging, result counts) reset it in afterGuestLocationCleared().
     */
    public function clearLocation(): void
    {
        $this->clearGuestLocation();

        $this->afterGuestLocationCleared();
    }

    /**
     * Runs after the guest cell was cleared. Consumers override this to drop
     * what the previous location produced.
     */
    protected function afterGuestLocationCleared(): void {}

    /**
     * Forget the guest cell and the browser's copy of it.
     */
    public function clearGuestLocation(): void
    {
        $this->adoptCell(null, null, null);

        $this->js(<<<'JS'
            if (window.GuestLocation) {
                window.GuestLocation.clearGuestCell();
            }
        JS);
    }

    private function adoptCell(?string $cell, ?string $source, ?string $label): void
    {
        $this->guestCell = $cell;
        $this->guestLocationSource = $cell === null ? null : $source;
        $this->guestLocationLabel = $cell === null ? null : $label;
    }

    /**
     * Enforce the per-session/IP cell-update rate limit (MEDIUM-4). True when
     * the caller must abort — silently retain the last accepted cell.
     */
    protected function tooManyGuestLocationUpdates(string $source): bool
    {
        // The budget itself (limits, key shape, log line) lives in
        // GuestLocationRateLimiter so the home-area cell bridge draws on the
        // very same one.
        return GuestLocationRateLimiter::tooManyUpdates($source);
    }
}
