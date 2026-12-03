import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    clearGuestCell,
    dispatchCellToLivewire,
    getCachedCell,
    getGuestCell,
    locateAndDispatch,
    requestBrowserCell,
    setGuestCell,
} from '../../resources/js/guest-location.js';

/*
 * guest-location.js — a cell is all the browser keeps or sends (D352, D360,
 * R121). A device fix is reduced to a geohash-5 cell before it leaves the
 * browser, a typed browse city comes back from the server as a cell, and the
 * pre-M086 precise fix under the legacy key is reduced and removed. A typed
 * city is never a home hint (R007).
 */

const STORAGE_KEY = 'rg_cell';
const LEGACY_STORAGE_KEY = 'rg_location';
const DAY_MS = 24 * 60 * 60 * 1000;
const TTL_DAYS = 30;

const BERLIN = { lat: 52.52, lng: 13.405 };
const BERLIN_CELL = 'u33dc'; // geohash-5 of Berlin, per the PHP encoder
const MUNICH = { lat: 48.1372, lng: 11.5756 };
const MUNICH_CELL = 'u281z';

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

/** The cached entry parsed, or null. */
function stored() {
    const raw = storedEntry();

    return raw === null ? null : JSON.parse(raw);
}

/** Every value in localStorage, flattened, to prove no coordinate is kept anywhere. */
function everythingStored() {
    return Object.keys(localStorage).map((key) => `${key}=${localStorage.getItem(key)}`).join('|');
}

/** A pre-M086 visitor: a precise fix under the legacy key. */
function seedLegacyFix({ lat, lng, source, timestamp = Date.now() }) {
    localStorage.setItem(LEGACY_STORAGE_KEY, JSON.stringify({ lat, lng, source, timestamp }));
}

beforeEach(() => {
    localStorage.clear();
});

afterEach(() => {
    // Drops the own property, so happy-dom's prototype getter (null) is back.
    delete navigator.geolocation;
    vi.restoreAllMocks();
});

describe('setGuestCell — the only writer, and it writes cells only', () => {
    it('keeps { cell, source, label } and nothing else', () => {
        setGuestCell(BERLIN_CELL, 'manual', 'Berlin');

        expect(stored()).toEqual({ cell: BERLIN_CELL, source: 'manual', label: 'Berlin', timestamp: expect.any(Number) });
    });

    it('refuses anything that is not a geohash-5 cell', () => {
        setGuestCell(BERLIN.lat, BERLIN.lng, 'browser');
        setGuestCell('u33d9\n', 'browser');
        setGuestCell('U33DC', 'browser');
        setGuestCell('u33d', 'browser');

        expect(storedEntry()).toBeNull();
    });
});

describe('getCachedCell — what a page replays for a returning visitor', () => {
    it('resolves the cached cell with its source and label, whatever the source', async () => {
        setGuestCell(BERLIN_CELL, 'manual', 'Berlin');

        await expect(getCachedCell()).resolves.toEqual({ cell: BERLIN_CELL, source: 'manual', label: 'Berlin' });
    });

    it('resolves null when nothing is cached', async () => {
        await expect(getCachedCell()).resolves.toBeNull();
    });

    it('resolves null for an expired entry (30-day TTL) and drops it', async () => {
        localStorage.setItem(STORAGE_KEY, JSON.stringify({ cell: BERLIN_CELL, source: 'browser', timestamp: Date.now() - (TTL_DAYS + 1) * DAY_MS }));

        await expect(getCachedCell()).resolves.toBeNull();
        expect(storedEntry()).toBeNull();
    });

    it('resolves null for a corrupt entry and drops it', async () => {
        localStorage.setItem(STORAGE_KEY, JSON.stringify({ cell: 'nope', source: 'browser' }));

        await expect(getCachedCell()).resolves.toBeNull();
        expect(storedEntry()).toBeNull();
    });
});

describe('the legacy precise fix — reduced to a cell once, then removed', () => {
    it('keeps a returning visitor\'s location as a cell and deletes the precise copy', async () => {
        seedLegacyFix({ ...BERLIN, source: 'browser' });

        await expect(getCachedCell()).resolves.toEqual({ cell: BERLIN_CELL, source: 'browser', label: null });

        expect(localStorage.getItem(LEGACY_STORAGE_KEY)).toBeNull();
        expect(stored().cell).toBe(BERLIN_CELL);
        // A second read does not need the legacy key any more.
        await expect(getCachedCell()).resolves.toEqual({ cell: BERLIN_CELL, source: 'browser', label: null });
    });

    it('keeps a typed city a typed city (source manual): still never a home hint', async () => {
        seedLegacyFix({ ...MUNICH, source: 'manual' });

        await expect(getCachedCell()).resolves.toEqual({ cell: MUNICH_CELL, source: 'manual', label: null });
        await expect(getGuestCell()).resolves.toBeNull();
    });

    it('deletes an expired or corrupt legacy fix and keeps nothing', async () => {
        seedLegacyFix({ ...BERLIN, source: 'browser', timestamp: Date.now() - (TTL_DAYS + 1) * DAY_MS });

        await expect(getCachedCell()).resolves.toBeNull();
        expect(localStorage.getItem(LEGACY_STORAGE_KEY)).toBeNull();
        expect(storedEntry()).toBeNull();
    });
});

describe('getGuestCell — a device cell is the only thing offered as a home hint', () => {
    it('resolves { cell, source } for a cached device cell', async () => {
        setGuestCell(BERLIN_CELL, 'browser');

        await expect(getGuestCell()).resolves.toEqual({ cell: BERLIN_CELL, source: 'browser' });
    });

    it('answers a cell and nothing more', async () => {
        setGuestCell(BERLIN_CELL, 'browser');

        const result = await getGuestCell();

        expect(Object.keys(result).sort()).toEqual(['cell', 'source']);
        expect(result.cell).toMatch(/^[0-9bcdefghjkmnpqrstuvwxyz]{5}$/);
    });

    it('ignores a typed browse city: a search filter is never a home hint', async () => {
        setGuestCell(BERLIN_CELL, 'manual', 'Berlin');

        await expect(getGuestCell()).resolves.toBeNull();
        // The browse location survives for the proximity features that need it.
        expect(stored().source).toBe('manual');
    });

    it('resolves null when nothing is cached', async () => {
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
        stubGeolocation((onSuccess) => onSuccess(position(MUNICH.lat, MUNICH.lng)));

        const result = await requestBrowserCell();

        expect(Object.keys(result)).toEqual(['cell']);
        expect(result.cell).toBe(MUNICH_CELL);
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
        setGuestCell(BERLIN_CELL, 'manual', 'Berlin');
        const before = storedEntry();
        const setItem = vi.spyOn(localStorage, 'setItem');
        const removeItem = vi.spyOn(localStorage, 'removeItem');
        const dispatchEvent = vi.spyOn(window, 'dispatchEvent');
        stubGeolocation((onSuccess) => onSuccess(position(MUNICH.lat, MUNICH.lng)));

        await expect(requestBrowserCell()).resolves.toEqual({ cell: MUNICH_CELL });

        expect(setItem).not.toHaveBeenCalled();
        expect(removeItem).not.toHaveBeenCalled();
        expect(storedEntry()).toBe(before);
        expect(dispatchEvent).not.toHaveBeenCalled();
    });
});

describe('locateAndDispatch — what the "use my location" button triggers', () => {
    it('keeps the cell, sends the cell, and never stores or sends the fix', async () => {
        stubGeolocation((onSuccess) => onSuccess(position(52.5200123456, 13.4049876543)));
        const dispatchEvent = vi.spyOn(window, 'dispatchEvent');

        await expect(locateAndDispatch()).resolves.toEqual({ cell: BERLIN_CELL });

        expect(dispatchEvent).toHaveBeenCalledTimes(1);
        const event = dispatchEvent.mock.calls[0][0];
        expect(event.type).toBe('guest-location-updated');
        expect(event.detail).toEqual({ cell: BERLIN_CELL, source: 'browser' });

        expect(stored()).toEqual({ cell: BERLIN_CELL, source: 'browser', label: null, timestamp: expect.any(Number) });
        expect(everythingStored()).not.toContain('52.52');
        expect(everythingStored()).not.toContain('13.40');
    });

    it('drops a stale legacy precise copy when a fresh cell is kept', async () => {
        seedLegacyFix({ ...BERLIN, source: 'browser' });
        stubGeolocation((onSuccess) => onSuccess(position(MUNICH.lat, MUNICH.lng)));

        await locateAndDispatch();

        expect(localStorage.getItem(LEGACY_STORAGE_KEY)).toBeNull();
        expect(stored().cell).toBe(MUNICH_CELL);
    });

    it('keeps and sends nothing when no fix is obtained', async () => {
        stubGeolocation((_onSuccess, onError) => onError({ code: 1, message: 'User denied Geolocation' }));
        const dispatchEvent = vi.spyOn(window, 'dispatchEvent');

        await expect(locateAndDispatch()).resolves.toBeNull();

        expect(dispatchEvent).not.toHaveBeenCalled();
        expect(everythingStored()).toBe('');
    });
});

describe('dispatchCellToLivewire', () => {
    it('dispatches the event with { cell, source }', () => {
        const dispatchEvent = vi.spyOn(window, 'dispatchEvent');

        dispatchCellToLivewire(BERLIN_CELL, 'manual');

        const event = dispatchEvent.mock.calls[0][0];
        expect(event.type).toBe('guest-location-updated');
        expect(event.detail).toEqual({ cell: BERLIN_CELL, source: 'manual' });
    });
});

describe('clearGuestCell', () => {
    it('removes the cell and any legacy precise fix', () => {
        setGuestCell(BERLIN_CELL, 'browser');
        seedLegacyFix({ ...BERLIN, source: 'browser' });

        clearGuestCell();

        expect(everythingStored()).toBe('');
    });
});

describe('window.GuestLocation contract', () => {
    it('exports the cell functions and nothing that could carry a fix', () => {
        expect(window.GuestLocation.getCachedCell).toBe(getCachedCell);
        expect(window.GuestLocation.getGuestCell).toBe(getGuestCell);
        expect(window.GuestLocation.setGuestCell).toBe(setGuestCell);
        expect(window.GuestLocation.clearGuestCell).toBe(clearGuestCell);
        expect(window.GuestLocation.requestBrowserCell).toBe(requestBrowserCell);
        expect(window.GuestLocation.dispatchCellToLivewire).toBe(dispatchCellToLivewire);
        expect(window.GuestLocation.locateAndDispatch).toBe(locateAndDispatch);

        // The pre-M086 float API is gone: nothing on the surface takes or
        // returns a latitude or a longitude.
        expect(Object.keys(window.GuestLocation).sort()).toEqual([
            'clearGuestCell',
            'dispatchCellToLivewire',
            'getCachedCell',
            'getGuestCell',
            'locateAndDispatch',
            'requestBrowserCell',
            'setGuestCell',
        ]);
    });

    it('registers no browser-event listener: callers reach it through $this->js()', async () => {
        vi.resetModules();
        const addEventListener = vi.spyOn(window, 'addEventListener');

        await import('../../resources/js/guest-location.js');

        expect(addEventListener).not.toHaveBeenCalled();
    });
});
