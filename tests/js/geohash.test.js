import { describe, expect, it } from 'vitest';
import { encode } from '../../resources/js/geohash.js';

/*
 * geohash.js — the browser-side twin of Geohash::encode()
 * (app/Services/Geohash.php). The two must agree: the cell a browser sends
 * must be the cell the server computes for the same point. Every expected
 * value below was produced by the PHP encoder, never by this module.
 */

const ALPHABET = '0123456789bcdefghjkmnpqrstuvwxyz';

// [lat, lng, precision, expected]
const PHP_VECTORS = [
    [52.52, 13.405, 5, 'u33dc'],
    [52.52, 13.405, 4, 'u33d'],
    [48.1372, 11.5756, 5, 'u281z'],
    [48.2082, 16.3738, 5, 'u2edk'],
    [47.3769, 8.5417, 5, 'u0qjd'],
];

describe('encode — parity with the PHP encoder', () => {
    it.each(PHP_VECTORS)('encode(%s, %s, %s) is %s', (lat, lng, precision, expected) => {
        expect(encode(lat, lng, precision)).toBe(expected);
    });

    it('defaults to 12 characters like Geohash::encode()', () => {
        expect(encode(52.52, 13.405)).toBe('u33dc0cppjs7');
    });

    it('takes latitude first: swapping the arguments lands in another cell', () => {
        expect(encode(13.405, 52.52, 5)).toBe('t4mk7');
        expect(encode(13.405, 52.52, 5)).not.toBe(encode(52.52, 13.405, 5));
    });

    it('interleaves longitude before latitude (the four quadrants of the origin)', () => {
        // First bit: east or west of the prime meridian. Second bit: north
        // or south of the equator. A latitude-first encoder would give
        // s, e, k, 7 for the same four points.
        expect(encode(1, 1, 1)).toBe('s');
        expect(encode(-1, 1, 1)).toBe('k');
        expect(encode(1, -1, 1)).toBe('e');
        expect(encode(-1, -1, 1)).toBe('7');
    });

    it('encodes other cities to the PHP cells', () => {
        expect(encode(-33.8688, 151.2093, 5)).toBe('r3gx2'); // Sydney
        expect(encode(64.1466, -21.9426, 5)).toBe('ge2ku'); // Reykjavík
        expect(encode(35.6762, 139.6503, 5)).toBe('xn76c'); // Tokyo
    });

    it('treats the lower edge as inside (>=): the origin is in the north-east half', () => {
        expect(encode(0, 0, 5)).toBe('s0000');
    });

    it('covers the poles and the antimeridian without wrapping', () => {
        expect(encode(90, 180, 5)).toBe('zzzzz');
        expect(encode(-90, -180, 5)).toBe('00000');
        expect(encode(90, 180, 12)).toBe('zzzzzzzzzzzz');
        expect(encode(-90, -180, 12)).toBe('000000000000');
    });
});

describe('encode — structure over a world-wide grid', () => {
    // Offsets of 7 and 11 degrees keep the sample points off cell edges.
    const points = [];
    for (let lat = -89; lat <= 90; lat += 7) {
        for (let lng = -179; lng <= 180; lng += 11) {
            points.push([lat, lng]);
        }
    }

    it('uses the base-32 alphabet without a, i, l, o', () => {
        for (const [lat, lng] of points) {
            expect(encode(lat, lng, 12)).toMatch(/^[0-9bcdefghjkmnpqrstuvwxyz]{12}$/);
        }
        expect(ALPHABET).toHaveLength(32);
    });

    it('is prefix-consistent: a shorter precision is the prefix of a longer one', () => {
        for (const [lat, lng] of points) {
            const full = encode(lat, lng, 12);
            expect(encode(lat, lng, 4)).toBe(full.slice(0, 4));
            expect(encode(lat, lng, 5)).toBe(full.slice(0, 5));
        }
    });
});

describe('encode — rejects input that cannot be a position', () => {
    it.each([
        ['NaN latitude', NaN, 13.405],
        ['NaN longitude', 52.52, NaN],
        ['infinite latitude', Infinity, 13.405],
        ['infinite longitude', 52.52, -Infinity],
        ['latitude above 90', 90.0001, 13.405],
        ['latitude below -90', -91, 13.405],
        ['longitude above 180', 52.52, 180.5],
        ['longitude below -180', 52.52, -181],
        ['a numeric string', '52.52', 13.405],
        ['undefined', undefined, 13.405],
        ['null', null, 13.405],
    ])('throws RangeError for %s instead of snapping it to a cell', (_label, lat, lng) => {
        expect(() => encode(lat, lng, 5)).toThrow(RangeError);
    });

    it('accepts the inclusive edges of the valid ranges', () => {
        expect(() => encode(-90, -180, 5)).not.toThrow();
        expect(() => encode(90, 180, 5)).not.toThrow();
    });

    it.each([
        ['zero', 0],
        ['negative', -1],
        ['fractional', 2.5],
        ['NaN', NaN],
        ['a string', '5'],
    ])('throws RangeError for a precision that is %s', (_label, precision) => {
        expect(() => encode(52.52, 13.405, precision)).toThrow(RangeError);
    });
});
