/**
 * GuestLocation — a visitor's coarse location, for guests and members alike.
 *
 * Storage key : rg_cell
 * Shape       : { cell: string, source: string, label: string|null, timestamp: number }
 * TTL         : 30 days
 *
 * A cell is all this module ever keeps or sends: a geohash-5 cell (about
 * 4.9 km × 3.0 km at Berlin's latitude) that a device fix is reduced to
 * before it leaves the browser, or that the server handed back for a city
 * the visitor typed. The precise fix exists only inside the Geolocation
 * API's success callback and is dropped as soon as its cell is computed —
 * never persisted, never dispatched (D352, D360, R121).
 *
 * Per D034 the value lives in localStorage only; there is no server-side
 * store for a guest. Two sources share the one entry:
 *   'browser' — a device fix, reduced to a cell. The only source that is
 *                ever offered as a member's home-area hint.
 *   'manual'  — a city the visitor typed, resolved by the server to a cell
 *                and a label. A search filter, never a home hint (R007).
 *
 * Events:
 *   'guest-location-updated' — { cell, source } dispatched on window; the
 *   HasGuestLocation trait listens for it. Never registered here: callers
 *   reach this module through $this->js().
 */

import { encode as encodeGeohash } from './geohash.js';

const STORAGE_KEY = 'rg_cell';

/** The pre-M086 cache: a precise fix as { lat, lng, source, timestamp }. Read once, then removed. */
const LEGACY_STORAGE_KEY = 'rg_location';

const TTL_MS = 30 * 24 * 60 * 60 * 1000; // 30 days

const MAX_CACHE_AGE_MS = 300_000; // 5 minutes -- reuse a cached position within this window

/** Length of the cell a fix or a resolved city is reduced to. */
const CELL_PRECISION = 5;

/**
 * The cached entry parsed, when it is a usable one; otherwise removed.
 *
 * @returns {{cell: string, source: string, label: string|null}|null}
 */
function readEntry() {
    try {
        const raw = localStorage.getItem(STORAGE_KEY);
        if (!raw) return null;

        const data = JSON.parse(raw);

        if (!data || typeof data.cell !== 'string' || typeof data.source !== 'string'
            || !/^[0-9bcdefghjkmnpqrstuvwxyz]{5}$/.test(data.cell)) {
            localStorage.removeItem(STORAGE_KEY);
            return null;
        }

        if (typeof data.timestamp !== 'number' || Date.now() - data.timestamp > TTL_MS) {
            localStorage.removeItem(STORAGE_KEY);
            return null;
        }

        return {
            cell: data.cell,
            source: data.source,
            label: typeof data.label === 'string' && data.label !== '' ? data.label : null,
        };
    } catch (_e) {
        return null;
    }
}

/**
 * A pre-M086 visitor still holds a precise fix under the legacy key. Reduce
 * it to its cell once, keep that, and delete the precise copy — a returning
 * visitor keeps a coarse location and the browser forgets the fix.
 */
function migrateLegacyFix() {
    try {
        const raw = localStorage.getItem(LEGACY_STORAGE_KEY);
        if (!raw) return null;

        localStorage.removeItem(LEGACY_STORAGE_KEY);

        const data = JSON.parse(raw);

        if (!data || typeof data.lat !== 'number' || typeof data.lng !== 'number') {
            return null;
        }

        if (typeof data.timestamp === 'number' && Date.now() - data.timestamp > TTL_MS) {
            return null;
        }

        const cell = encodeGeohash(data.lat, data.lng, CELL_PRECISION);
        const source = data.source === 'browser' ? 'browser' : 'manual';

        return { cell, source, label: null };
    } catch (_e) {
        return null;
    }
}

/**
 * The visitor's cached cell, whatever its source — what a page replays on
 * mount so a returning visitor is not asked again.
 *
 * @returns {Promise<{cell: string, source: string, label: string|null}|null>}
 *   Resolves null when nothing usable is cached. Never rejects.
 */
export async function getCachedCell() {
    const cached = readEntry();
    if (cached !== null) {
        return cached;
    }

    const migrated = migrateLegacyFix();

    if (migrated !== null) {
        setGuestCell(migrated.cell, migrated.source, migrated.label);
    }

    return migrated;
}

/**
 * The cached cell when it came from a device fix: the one thing that is
 * ever offered as a member's home-area hint. A typed city is a search
 * filter and never a suggestion (R007). Shares the 30-day TTL, so a stale
 * fix is not a hint either.
 *
 * @returns {Promise<{cell: string, source: string}|null>}
 *   Resolves { cell, source: 'browser' }, or null. Never rejects.
 */
export async function getGuestCell() {
    const cached = await getCachedCell();

    if (!cached || cached.source !== 'browser') {
        return null;
    }

    return { cell: cached.cell, source: cached.source };
}

/**
 * Persist a cell. The only writer: nothing finer than a cell can be stored.
 *
 * @param {string} cell   a geohash-5 cell
 * @param {string} source 'browser' or 'manual'
 * @param {string|null} [label] the city name for a typed city, else null
 */
// CodeQL [js/cleartext-storage-of-sensitive-information] is a false positive here:
// the stored value is a geohash-5 cell (kilometres wide), which identifies an
// area, never a person, and is the same value the member's home area holds.
export function setGuestCell(cell, source, label = null) {
    try {
        if (!/^[0-9bcdefghjkmnpqrstuvwxyz]{5}$/.test(cell)) {
            return;
        }

        const payload = { cell, source, label, timestamp: Date.now() };
        localStorage.setItem(STORAGE_KEY, JSON.stringify(payload)); // CodeQL [js/cleartext-storage-of-sensitive-information]
    } catch (_e) {
        // localStorage may be full or disabled — fail silently.
    }
}

/**
 * Forget the cached cell. What a "clear location" control triggers; the
 * legacy precise fix goes with it.
 */
export function clearGuestCell() {
    try {
        localStorage.removeItem(STORAGE_KEY);
        localStorage.removeItem(LEGACY_STORAGE_KEY);
    } catch (_e) {
        // localStorage may be disabled — fail silently.
    }
}

/**
 * Ask the Geolocation API once and reduce the fix to a cell.
 *
 * Nothing is persisted here: the precise fix exists only inside the success
 * callback and is dropped as soon as its cell has been computed. Low
 * accuracy is requested on purpose — a cell is kilometres wide.
 *
 * @param {{ timeout?: number }} [options]
 * @returns {Promise<{cell: string}|null>}
 *   Resolves { cell }, or null when geolocation is unsupported, permission
 *   is denied, or the position is unavailable or unusable. Never rejects.
 */
export function requestBrowserCell({ timeout = 10000 } = {}) {
    return new Promise((resolve) => {
        if (!navigator.geolocation) {
            return resolve(null);
        }

        navigator.geolocation.getCurrentPosition(
            (position) => {
                try {
                    const { latitude, longitude } = position.coords;
                    resolve({ cell: encodeGeohash(latitude, longitude, CELL_PRECISION) });
                } catch (_e) {
                    // A fix that is not a valid position is no fix at all.
                    resolve(null);
                }
            },
            () => resolve(null),
            { enableHighAccuracy: false, timeout, maximumAge: MAX_CACHE_AGE_MS },
        );
    });
}

/**
 * Hand a cell to Livewire. The HasGuestLocation trait listens for this.
 *
 * @param {string} cell
 * @param {string} source
 */
export function dispatchCellToLivewire(cell, source) {
    window.dispatchEvent(
        new CustomEvent('guest-location-updated', { detail: { cell, source } }),
    );
}

/**
 * Convenience: one Geolocation API call, its cell kept and sent, in one
 * call. What the "use my location" buttons trigger.
 *
 * @returns {Promise<{cell: string}|null>} null when no fix was obtained
 */
export async function locateAndDispatch() {
    const result = await requestBrowserCell();

    if (result === null) {
        return null;
    }

    setGuestCell(result.cell, 'browser');

    // A fresh cell makes any pre-M086 precise copy moot: drop it now rather
    // than at the next read.
    try {
        localStorage.removeItem(LEGACY_STORAGE_KEY);
    } catch (_e) {
        // localStorage may be disabled — the cell was already sent.
    }

    dispatchCellToLivewire(result.cell, 'browser');

    return result;
}

// Expose on window for console / Blade script-tag usage.
window.GuestLocation = {
    getCachedCell,
    getGuestCell,
    setGuestCell,
    clearGuestCell,
    requestBrowserCell,
    dispatchCellToLivewire,
    locateAndDispatch,
};
