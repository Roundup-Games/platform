/**
 * Geohash — the browser-side twin of App\Services\Geohash::encode().
 *
 * Same base-32 alphabet, same longitude-first bit interleaving, so a fix
 * encoded here lands in the cell the server computes for the same point.
 * This is where a precise device fix is reduced to a coarse cell before it
 * leaves the page (D360): once a cell exists, the coordinates are dropped.
 */

const BASE32 = '0123456789bcdefghjkmnpqrstuvwxyz';
const BITS = [16, 8, 4, 2, 1];

/**
 * Encode a latitude/longitude pair into a geohash string.
 *
 * Identical output to Geohash::encode() in PHP for any valid position.
 * Input that cannot be a position is rejected rather than clamped into a
 * plausible cell: a NaN fix must never snap a member to a real place.
 *
 * @param {number} lat  Latitude (-90 to 90)
 * @param {number} lng  Longitude (-180 to 180)
 * @param {number} [precision=12]  Number of characters in the output
 * @returns {string} The geohash string
 * @throws {RangeError} When a coordinate is not a finite number in range, or precision is not a positive integer
 */
export function encode(lat, lng, precision = 12) {
    if (!Number.isFinite(lat) || lat < -90 || lat > 90) {
        throw new RangeError('lat must be a finite number between -90 and 90.');
    }
    if (!Number.isFinite(lng) || lng < -180 || lng > 180) {
        throw new RangeError('lng must be a finite number between -180 and 180.');
    }
    if (!Number.isInteger(precision) || precision < 1) {
        throw new RangeError('precision must be a positive integer.');
    }

    let latRange = [-90.0, 90.0];
    let lngRange = [-180.0, 180.0];

    let geohash = '';
    let bits = 0;
    let bitCount = 0;
    let isLng = true; // interleaving: longitude first

    while (geohash.length < precision) {
        const range = isLng ? lngRange : latRange;
        const value = isLng ? lng : lat;
        const mid = (range[0] + range[1]) / 2;

        if (value >= mid) {
            bits |= BITS[bitCount];
            range[0] = mid;
        } else {
            range[1] = mid;
        }

        isLng = !isLng;

        if (bitCount < 4) {
            bitCount++;
        } else {
            geohash += BASE32[bits];
            bits = 0;
            bitCount = 0;
        }
    }

    return geohash;
}
