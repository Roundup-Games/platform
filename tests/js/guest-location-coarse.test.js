import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { getGuestCell, requestBrowserCell, setGuestLocation } from '../../resources/js/guest-location.js';

/*
 * guest-location.js — home-area hints (D352, D360, R007): a member's device
 * fix is reduced to a geohash-5 cell in the browser before it reaches the
 * server, and a typed browse city is never a home hint. The precise
 * browse-location functions are untouched; their consumers (NearbySessions,
 * VenueDirectory) cover them.
 */

const STORAGE_KEY = 'rg_location';
const DAY_MS = 24 * 60 * 60 * 1000;
const TTL_DAYS = 30;

const BERLIN = { lat: 52.52, lng: 13.405 };
const BERLIN_CELL = 'u33dc'; // geohash-5 of Berlin, per the PHP encoder

const POSITION_UNAVAILABLE = 2;
const POSITION_TIMEOUT = 3;

/** A Geolocation API success position. */
function position(lat, lng) {
    return { coords: { latitude: lat, longitude: lng, accuracy: 25 }, timestamp: Date.now() };
}

/**
 * Replace navigator.geolocation with a fake whose getCurrentPosition
 * records every call and answers on a microtask, like a real browser.
 * `answer(onSuccess, onError)` decides what the answer is.
 */
function stubGeolocation(answer) {
    const getCurrentPosition = vi.fn((onSuccess, onError) => {
        queueMicrotask(() => answer(onSuccess, onError));
    });

    Object.defineProperty(navigator, 'geolocation', {
        value: { getCurrentPosition },
        configurable: true,
        writable: true,
    });

    return getCurrentPosition;
}

/** The cached entry exactly as stored, or null. */
function storedEntry() {
    return localStorage.getItem(STORAGE_KEY);
}

beforeEach(() => {
    localStorage.clear();
});

afterEach(() => {
    // Drops the own property, so happy-dom's prototype getter (null) is back.
    delete navigator.geolocation;
    vi.restoreAllMocks();
});

describe('getGuestCell — the cached location reduced to a home-area cell', () => {
    it('resolves { cell, source } for a cached browser fix', async () => {
        setGuestLocation(BERLIN.lat, BERLIN.lng, 'browser');

        await expect(getGuestCell()).resolves.toEqual({ cell: BERLIN_CELL, source: 'browser' });
    });

    it('reduces the fix to five characters: the cell is all a caller receives', async () => {
        setGuestLocation(BERLIN.lat, BERLIN.lng, 'browser');

        const result = await getGuestCell();

        expect(Object.keys(result).sort()).toEqual(['cell', 'source']);
        expect(result.cell).toMatch(/^[0-9bcdefghjkmnpqrstuvwxyz]{5}$/);
    });

    it('ignores a typed browse city (source manual): a search filter is never a home hint', async () => {
        setGuestLocation(BERLIN.lat, BERLIN.lng, 'manual');

        await expect(getGuestCell()).resolves.toBeNull();
        // The browse location survives for the proximity features that need it.
        expect(JSON.parse(storedEntry()).source).toBe('manual');
    });

    it('resolves null when nothing is cached', async () => {
        await expect(getGuestCell()).resolves.toBeNull();
    });

    it('resolves null for an expired fix (it shares the 30-day TTL)', async () => {
        const stale = { ...BERLIN, source: 'browser', timestamp: Date.now() - (TTL_DAYS + 1) * DAY_MS };
        localStorage.setItem(STORAGE_KEY, JSON.stringify(stale));

        await expect(getGuestCell()).resolves.toBeNull();
    });

    it('resolves null, not a rejection, when the cached fix is not a valid position', async () => {
        const corrupt = { lat: 999, lng: BERLIN.lng, source: 'browser', timestamp: Date.now() };
        localStorage.setItem(STORAGE_KEY, JSON.stringify(corrupt));

        await expect(getGuestCell()).resolves.toBeNull();
    });
});

describe('requestBrowserCell — one Geolocation API call, a cell out, nothing kept', () => {
    it('resolves the geohash-5 cell of the fix and asks the API exactly once', async () => {
        const getCurrentPosition = stubGeolocation((onSuccess) => onSuccess(position(BERLIN.lat, BERLIN.lng)));

        await expect(requestBrowserCell()).resolves.toEqual({ cell: BERLIN_CELL });
        expect(getCurrentPosition).toHaveBeenCalledTimes(1);
    });

    it('asks for a coarse fix on purpose and passes the timeout through', async () => {
        const getCurrentPosition = stubGeolocation((onSuccess) => onSuccess(position(BERLIN.lat, BERLIN.lng)));

        await requestBrowserCell({ timeout: 2500 });

        expect(getCurrentPosition).toHaveBeenCalledWith(
            expect.any(Function),
            expect.any(Function),
            expect.objectContaining({ enableHighAccuracy: false, timeout: 2500 }),
        );
    });

    it('returns only the cell: the precise fix never leaves the callback', async () => {
        stubGeolocation((onSuccess) => onSuccess(position(48.1372, 11.5756)));

        const result = await requestBrowserCell();

        expect(Object.keys(result)).toEqual(['cell']);
        expect(result.cell).toBe('u281z');
    });

    it('resolves null when permission is denied, after a single request', async () => {
        const getCurrentPosition = stubGeolocation((_onSuccess, onError) =>
            onError({ code: 1, message: 'User denied Geolocation' }),
        );

        await expect(requestBrowserCell()).resolves.toBeNull();
        expect(getCurrentPosition).toHaveBeenCalledTimes(1);
    });

    it.each([
        ['the position is unavailable', POSITION_UNAVAILABLE],
        ['the request times out', POSITION_TIMEOUT],
        ['an unknown error is reported', 0],
    ])('resolves null when %s', async (_label, code) => {
        stubGeolocation((_onSuccess, onError) => onError({ code, message: 'failed' }));

        await expect(requestBrowserCell()).resolves.toBeNull();
    });

    it('resolves null when geolocation is unsupported', async () => {
        // happy-dom ships no geolocation: this is the unsupported browser.
        expect(navigator.geolocation).toBeNull();

        await expect(requestBrowserCell()).resolves.toBeNull();
    });

    it('resolves null when the fix is not a valid position', async () => {
        stubGeolocation((onSuccess) => onSuccess(position(NaN, BERLIN.lng)));

        await expect(requestBrowserCell()).resolves.toBeNull();
    });

    it('writes nothing to localStorage and dispatches no event', async () => {
        // A typed browse city is cached; the request must not disturb it.
        // (requestBrowserLocation() always persists a fix, so an untouched
        // cache is also proof that it was not called.)
        setGuestLocation(BERLIN.lat, BERLIN.lng, 'manual');
        const before = storedEntry();
        const setItem = vi.spyOn(localStorage, 'setItem');
        const removeItem = vi.spyOn(localStorage, 'removeItem');
        const dispatchEvent = vi.spyOn(window, 'dispatchEvent');
        stubGeolocation((onSuccess) => onSuccess(position(48.1372, 11.5756)));

        await expect(requestBrowserCell()).resolves.toEqual({ cell: 'u281z' });

        expect(setItem).not.toHaveBeenCalled();
        expect(removeItem).not.toHaveBeenCalled();
        expect(storedEntry()).toBe(before);
        expect(dispatchEvent).not.toHaveBeenCalled();
    });
});

describe('window.GuestLocation contract', () => {
    it('exports both cell functions next to the browse-location functions', () => {
        expect(window.GuestLocation.getGuestCell).toBe(getGuestCell);
        expect(window.GuestLocation.requestBrowserCell).toBe(requestBrowserCell);

        for (const name of [
            'getGuestLocation',
            'setGuestLocation',
            'requestBrowserLocation',
            'dispatchToLivewire',
            'locateAndDispatch',
        ]) {
            expect(typeof window.GuestLocation[name]).toBe('function');
        }
    });

    it('registers no browser-event listener: callers reach it through $this->js()', async () => {
        vi.resetModules();
        const addEventListener = vi.spyOn(window, 'addEventListener');

        await import('../../resources/js/guest-location.js');

        expect(addEventListener).not.toHaveBeenCalled();
    });
});
