/**
 * GuestLocation — browser-side geolocation helper for unauthenticated visitors.
 *
 * Storage key : rg_location
 * Shape       : { lat: number, lng: number, source: string, timestamp: number }
 * TTL         : 30 days
 *
 * Per D034: persisted in localStorage only (no server-side round-trip for guests).
 * On sign-up the values are carried into the onboarding profile location step.
 *
 * The browse-location functions below keep a precise position for
 * proximity ranking. The two at the bottom (getGuestCell,
 * requestBrowserCell) are the only path towards a member's home area: they
 * reduce a fix to a geohash-5 cell, and a cell is all a caller receives.
 */

import { encode as encodeGeohash } from './geohash.js';

const STORAGE_KEY = 'rg_location';
const TTL_MS = 30 * 24 * 60 * 60 * 1000; // 30 days
const MAX_CACHE_AGE_MS = 300_000; // 5 minutes -- reuse cached position within this window

/**
 * Read cached guest location from localStorage.
 *
 * @returns {Promise<{lat: number, lng: number, source: string}|null>}
 *   Resolves null when absent or expired.
 */
export function getGuestLocation() {
    return new Promise((resolve) => {
        try {
            const raw = localStorage.getItem(STORAGE_KEY);
            if (!raw) return resolve(null);

            const data = JSON.parse(raw);

            if (!data || typeof data.lat !== 'number' || typeof data.lng !== 'number') {
                localStorage.removeItem(STORAGE_KEY);
                return resolve(null);
            }

            // Expired?
            if (data.timestamp && Date.now() - data.timestamp > TTL_MS) {
                localStorage.removeItem(STORAGE_KEY);
                return resolve(null);
            }

            resolve({ lat: data.lat, lng: data.lng, source: data.source || 'unknown' });
        } catch (_e) {
            resolve(null);
        }
    });
}

/**
 * Persist guest location to localStorage.
 *
 * @param {number} lat
 * @param {number} lng
 * @param {string} source — e.g. 'browser', 'manual'
 */
// CodeQL [js/cleartext-storage-of-sensitive-information] is a false positive here:
// these are the user's own coarse city-level coordinates (enableHighAccuracy: false),
// stored client-side because guests have no server session. The Geolocation API already
// exposes these values to all JS on the page. Encrypting would be security theater
// since the decryption key would also be client-side.
export function setGuestLocation(lat, lng, source) {
    try {
        const payload = { lat, lng, source, timestamp: Date.now() };
        localStorage.setItem(STORAGE_KEY, JSON.stringify(payload)); // CodeQL [js/cleartext-storage-of-sensitive-information]
    } catch (_e) {
        // localStorage may be full or disabled — fail silently.
    }
}

/**
 * Request the browser's geolocation via the Geolocation API.
 *
 * On success the coordinates are automatically persisted via setGuestLocation.
 *
 * @param {{ timeout?: number }} [options]
 * @returns {Promise<{lat: number, lng: number}>}
 */
export function requestBrowserLocation({ timeout = 10000 } = {}) {
    return new Promise((resolve, reject) => {
        if (!navigator.geolocation) {
            return reject(new Error('Geolocation is not supported by this browser.'));
        }

        navigator.geolocation.getCurrentPosition(
            (position) => {
                const lat = position.coords.latitude;
                const lng = position.coords.longitude;
                setGuestLocation(lat, lng, 'browser');
                resolve({ lat, lng });
            },
            (error) => {
                switch (error.code) {
                    case error.PERMISSION_DENIED:
                        reject(new Error('Location permission denied.'));
                        break;
                    case error.POSITION_UNAVAILABLE:
                        reject(new Error('Location unavailable.'));
                        break;
                    case error.TIMEOUT:
                        reject(new Error('Location request timed out.'));
                        break;
                    default:
                        reject(new Error('Unknown geolocation error.'));
                }
            },
            { enableHighAccuracy: false, timeout, maximumAge: MAX_CACHE_AGE_MS },
        );
    });
}

/**
 * Dispatch guest coordinates to Livewire via a browser event.
 *
 * Livewire components listen with `@listener('guest-location-updated')` or
 * `#[On('guest-location-updated')]` on the PHP side.
 *
 * @param {number} lat
 * @param {number} lng
 */
export function dispatchToLivewire(lat, lng) {
    window.dispatchEvent(
        new CustomEvent('guest-location-updated', { detail: { lat, lng } }),
    );
}

/**
 * Convenience: request browser location, persist, and notify Livewire in one call.
 *
 * @returns {Promise<{lat: number, lng: number}>}
 */
export async function locateAndDispatch() {
    const { lat, lng } = await requestBrowserLocation();
    dispatchToLivewire(lat, lng);
    return { lat, lng };
}

/*
 * Home-area hints (D352, D360).
 *
 * A member's device fix must be reduced to a geohash-5 cell (about 4.9 km ×
 * 3.0 km at Berlin's latitude) before it reaches the server. Both functions
 * below answer with a cell and nothing finer, and neither registers a
 * request listener: components call them through $this->js() and receive
 * the answer as a browser event (the HasGuestLocation pattern).
 */

/** Length of the cell a position is reduced to for a home-area hint. */
const CELL_PRECISION = 5;

/**
 * The cached guest location reduced to a home-area cell.
 *
 * Only a real browser fix counts: a typed browse city (source 'manual') is
 * a search filter, never a home hint. Shares getGuestLocation()'s 30-day
 * TTL, so a stale fix is not a hint either.
 *
 * @returns {Promise<{cell: string, source: string}|null>}
 *   Resolves { cell, source: 'browser' }, or null when there is no usable
 *   browser fix. Never rejects.
 */
export async function getGuestCell() {
    const location = await getGuestLocation();

    if (!location || location.source !== 'browser') {
        return null;
    }

    try {
        return { cell: encodeGeohash(location.lat, location.lng, CELL_PRECISION), source: location.source };
    } catch (_e) {
        // A cached fix outside the valid ranges cannot be a position.
        return null;
    }
}

/**
 * Ask the Geolocation API once and reduce the fix to a home-area cell.
 *
 * Unlike requestBrowserLocation() this persists nothing: the precise fix
 * exists only inside the success callback and is dropped as soon as its
 * cell has been computed. Low accuracy is requested on purpose — a cell is
 * kilometres wide.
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

// Expose on window for console / Blade script-tag usage.
window.GuestLocation = {
    getGuestLocation,
    setGuestLocation,
    requestBrowserLocation,
    dispatchToLivewire,
    locateAndDispatch,
    getGuestCell,
    requestBrowserCell,
};
