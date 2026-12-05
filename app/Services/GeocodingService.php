<?php

namespace App\Services;

use App\Support\Country;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

/**
 * Geocoding service for address → lat/lng conversion.
 *
 * Uses OpenStreetMap Nominatim as the default provider (free, no API key required).
 * Architecture is swappable — switch the `services.nominatim` config entry or subclass for Google Maps, etc.
 *
 * Every upstream request follows one path (rememberNullable()): cached per
 * lookup, collapsed under a per-key lock, and admitted one per second
 * app-wide (Nominatim's usage policy; D354, D360). Country codes are the
 * app's ISO alpha-3 on both sides of this class (D173). No log line written
 * here carries a query, an address or a coordinate.
 *
 * A city comes back with its names per supported language (D390): the
 * request asks for namedetails, and the City shape carries `name:<locale>`
 * — or the local `name` where a language has none. lookupCities() fetches
 * the same for identities a hub already carries, many per request.
 *
 * @phpstan-type City array{osm_type: string, osm_id: int, osm_class: string, wikidata_id: string|null, name: string, names: array<string, string>, country_code: string|null, latitude: float, longitude: float}
 * @phpstan-type Place array{osm_type: string, osm_id: int, osm_class: string, wikidata_id: string|null, name: string, display_name: string, latitude: float, longitude: float, address: array<string, string>, addresstype: string|null, country_code: string|null, place_id: string|null}
 * @phpstan-type Bbox array{minLat: float, maxLat: float, minLng: float, maxLng: float}
 */
class GeocodingService
{
    /** TTL for negative results ("no match" / upstream failure). */
    private const NEGATIVE_TTL = 300;

    /** A city or district is a stable fact about a quantised point: keep it long. */
    private const LONG_TTL = 2_592_000; // 30 days

    /** The app-wide budget: one upstream request per second, shared by every caller and worker. */
    private const SLOT_KEY = 'nominatim:global';

    private const SLOT_MAX_ATTEMPTS = 1;

    private const SLOT_DECAY_SECONDS = 1;

    /** How long a lookup waits for a slot before it is dropped. */
    private const SLOT_WAIT_SECONDS = 3;

    private const SLOT_POLL_MILLISECONDS = 250;

    /** Serialises the slot's check-then-hit across workers. */
    private const SLOT_LOCK = 'nominatim:global:lock';

    private const SLOT_LOCK_SECONDS = 2;

    private const SEARCH_LIMIT = 5;

    /**
     * How many OSM ids one /lookup request carries (Nominatim's ceiling).
     */
    private const LOOKUP_LIMIT = 50;

    /**
     * Longest name stored per language — the back office's field limit.
     */
    private const NAME_MAX_LENGTH = 120;

    /**
     * The shape of a cached city. A city cached before names were part of
     * the shape (D390) would answer without them for 30 days; a new prefix
     * lets those entries expire unused.
     */
    private const CITY_CACHE_VERSION = 2;

    /** Address types Nominatim reports for a city-level object at zoom=10. */
    private const CITY_ADDRESS_TYPES = ['city', 'town', 'village', 'municipality', 'county'];

    /** Address types of a district-scale object at zoom=13. */
    private const DISTRICT_ADDRESS_TYPES = ['borough', 'suburb', 'city_district', 'quarter'];

    private const DEFAULT_BASE_URL = 'https://nominatim.openstreetmap.org';

    private string $baseUrl;

    private string $userAgent;

    private int $cacheTtl;

    private int $timeout;

    public function __construct(
        ?string $baseUrl = null,
        ?string $userAgent = null,
        ?int $cacheTtl = null,
        ?int $timeout = null,
    ) {
        // A present-but-blank env key yields '' from env(); that must fall through to the
        // default rather than override it (KNOWLEDGE L332).
        $this->baseUrl = $baseUrl ?? self::configString('services.nominatim.base_url') ?? self::DEFAULT_BASE_URL;
        $this->userAgent = $userAgent ?? self::configString('services.nominatim.user_agent') ?? (self::configString('app.name') ?? 'App').'/'.app()->version();
        $this->cacheTtl = $cacheTtl ?? 3600; // 1 hour default
        $this->timeout = $timeout ?? 10;
    }

    /**
     * Geocode an address string to coordinates.
     *
     * Returns an array with lat, lng, display_name, and raw response data,
     * or null if no results found.
     *
     * @param  string  $address  The address to geocode
     * @param  array<string, mixed>  $options  Additional Nominatim parameters (countrycodes, limit, etc.)
     * @return array{lat: float, lng: float, display_name: string, place_id: string, raw: array<int|string, mixed>}|null
     */
    public function geocode(string $address, array $options = []): ?array
    {
        $cacheKey = $this->cacheKey($address, $options);

        return $this->rememberNullable('geocode', $cacheKey, fn () => $this->fetchGeocode($address, $options));
    }

    /**
     * Resolve a point to its city: the city-level administrative object Nominatim
     * returns at zoom=10, carrying the stable OSM identity hubs are keyed on (D357).
     *
     * Both coordinates are rounded to two decimals (about 1 km) before they are
     * sent or cached, so every point of a cell shares one lookup and no precise
     * position leaves the app (D360). Callers pass a cell centre.
     *
     * @return City|null null when nothing city-level is found, the call failed, or no request slot was free
     */
    public function reverseCity(float $lat, float $lng): ?array
    {
        $lat = self::quantise($lat, 2);
        $lng = self::quantise($lng, 2);

        return $this->rememberNullable(
            'reverse_city',
            'geocode:city:'.self::CITY_CACHE_VERSION.':'.md5("{$lat},{$lng}"),
            fn (): ?array => $this->cityOf($this->get('reverse_city', 'reverse', [
                'lat' => $lat,
                'lon' => $lng,
                'zoom' => 10,
                'format' => 'jsonv2',
                'addressdetails' => 1,
                'extratags' => 1,
                'namedetails' => 1,
            ])),
            self::LONG_TTL,
        );
    }

    /**
     * Resolve a point to the name of its district: the borough, suburb,
     * city_district or quarter Nominatim returns at zoom=13.
     *
     * Coordinates are rounded to three decimals (about 100 m) before they are
     * sent or cached; the answer is cached for a long time.
     *
     * @return string|null null when nothing district-level is found, the call failed, or no request slot was free
     */
    public function reverseDistrict(float $lat, float $lng): ?string
    {
        $lat = self::quantise($lat, 3);
        $lng = self::quantise($lng, 3);

        $district = $this->rememberNullable(
            'reverse_district',
            'geocode:district:'.md5("{$lat},{$lng}"),
            function () use ($lat, $lng): ?array {
                $body = $this->get('reverse_district', 'reverse', [
                    'lat' => $lat,
                    'lon' => $lng,
                    'zoom' => 13,
                    'format' => 'jsonv2',
                ]);

                if (! is_array($body) || ! in_array($body['addresstype'] ?? null, self::DISTRICT_ADDRESS_TYPES, true)) {
                    return null;
                }

                $name = $body['name'] ?? null;

                return is_string($name) && $name !== '' ? ['name' => $name] : null;
            },
            self::LONG_TTL,
        );

        return $district['name'] ?? null;
    }

    /**
     * Search for cities by name, for the candidate list a member picks a hub from.
     * Only city-level results come back: the same filter and shape as reverseCity().
     *
     * @param  array<int, string>|null  $countryCodes  ISO alpha-3 codes to restrict the search to; null searches everywhere
     * @return list<City> at most five; empty when nothing city-level matched, the call failed, or no request slot was free
     */
    public function searchCities(string $query, ?array $countryCodes = null): array
    {
        $query = trim($query);

        if ($query === '') {
            return [];
        }

        $countries = self::nominatimCountryCodes($countryCodes);

        return $this->rememberNullable(
            'search_cities',
            self::lookupKey('geocode:cities:'.self::CITY_CACHE_VERSION.':', $query, $countries),
            function () use ($query, $countries): ?array {
                $cities = [];

                foreach ($this->results('search_cities', $query, $countries) ?? [] as $result) {
                    if (count($cities) === self::SEARCH_LIMIT) {
                        break;
                    }

                    $city = $this->cityOf($result);

                    if ($city !== null) {
                        $cities[] = $city;
                    }
                }

                return $cities === [] ? null : $cities;
            },
        ) ?? [];
    }

    /**
     * The cities behind OSM identities, in one request per LOOKUP_LIMIT ids:
     * how a hub that already carries its identity learns what OpenStreetMap
     * calls it in each language, without a search per hub (D390). /lookup
     * answers only the ids it knows, in any order; match by the OSM triple.
     * A chunk that fails, or gets no request slot, is simply absent.
     *
     * @param  array<int, array{osm_type: string, osm_id: int}>  $identities
     * @return list<City>
     */
    public function lookupCities(array $identities): array
    {
        $ids = [];

        foreach ($identities as $identity) {
            $prefix = Str::upper(Str::substr($identity['osm_type'], 0, 1));

            if (in_array($prefix, ['N', 'W', 'R'], true) && $identity['osm_id'] > 0) {
                $ids[] = $prefix.$identity['osm_id'];
            }
        }

        $cities = [];

        foreach (array_chunk(array_values(array_unique($ids)), self::LOOKUP_LIMIT) as $chunk) {
            /** @var list<City>|null $found */
            $found = $this->rememberNullable(
                'lookup_cities',
                'geocode:lookup:'.self::CITY_CACHE_VERSION.':'.md5(implode(',', $chunk)),
                fn (): ?array => $this->cityList($this->get('lookup_cities', 'lookup', [
                    'osm_ids' => implode(',', $chunk),
                    'format' => 'jsonv2',
                    'addressdetails' => 1,
                    'extratags' => 1,
                    'namedetails' => 1,
                ])),
                self::LONG_TTL,
            );

            if ($found !== null) {
                $cities = [...$cities, ...$found];
            }
        }

        return $cities;
    }

    /**
     * Search for places by name: venues, streets, POIs, cities — anything Nominatim finds.
     *
     * @param  array<int, string>|null  $countryCodes  ISO alpha-3 codes to restrict the search to; null searches everywhere
     * @return list<Place> at most five; empty when nothing matched, the call failed, or no request slot was free
     */
    public function searchPlaces(string $query, ?array $countryCodes = null): array
    {
        $query = trim($query);

        if ($query === '') {
            return [];
        }

        $countries = self::nominatimCountryCodes($countryCodes);

        return $this->rememberNullable(
            'search_places',
            self::lookupKey('geocode:places:', $query, $countries),
            fn (): ?array => $this->placeResults($this->results('search_places', $query, $countries)),
        ) ?? [];
    }

    /**
     * Search for places by name inside a bounding box only (viewbox + bounded=1).
     *
     * @param  Bbox  $bbox  the box results must lie in (BBox::toArray() shape)
     * @return list<Place> at most five; empty when nothing matched, the call failed, or no request slot was free
     */
    public function searchNeighborhoods(string $query, array $bbox): array
    {
        $query = trim($query);

        if ($query === '') {
            return [];
        }

        $countries = [];

        return $this->rememberNullable(
            'search_neighborhoods',
            self::lookupKey('geocode:neighborhoods:', $query, $countries, $bbox),
            fn (): ?array => $this->placeResults($this->results('search_neighborhoods', $query, $countries, $bbox)),
        ) ?? [];
    }

    /**
     * Cache wrapper that actually caches null results.
     *
     * Cache::remember re-executes the closure when it returns null (null is
     * indistinguishable from a cache miss), so every typo'd or unresolvable
     * address re-hit Nominatim — whose usage policy is 1 req/s — from every
     * Livewire picker. Negatives are cached under a false sentinel with a
     * short TTL, and a lock collapses concurrent misses (stampede) into a
     * single upstream call.
     *
     * The upstream call happens only here, and only after a slot has been
     * taken from the app-wide budget (acquireSlot()). A lookup that gets no
     * slot is not an answer and is never cached.
     *
     * @template TResult of array
     *
     * @param  callable(): (TResult|null)  $fetch
     * @param  int|null  $ttl  seconds a result is kept; null uses the default
     * @return TResult|null
     */
    private function rememberNullable(string $operation, string $cacheKey, callable $fetch, ?int $ttl = null): ?array
    {
        $cached = $this->readCached($cacheKey);
        if ($cached['hit']) {
            /** @var TResult|null */
            return $cached['value'];
        }

        // Lock TTL must exceed the worst-case upstream call (3s slot wait + 10s HTTP
        // timeout) or the lock can expire mid-fetch and let a second caller
        // through — exactly the duplicate Nominatim request this exists to prevent.
        $lock = Cache::lock("{$cacheKey}:lock", 15);

        try {
            /** @var array{throttled: bool, value: array<mixed>|null} $outcome */
            $outcome = $lock->block(5, function () use ($operation, $cacheKey, $fetch, $ttl): array {
                // Re-check after acquiring — another request may have warmed it.
                $cached = $this->readCached($cacheKey);
                if ($cached['hit']) {
                    return ['throttled' => false, 'value' => $cached['value']];
                }

                if (! $this->acquireSlot($operation)) {
                    return ['throttled' => true, 'value' => null];
                }

                $result = $fetch();
                $this->putNullable($cacheKey, $result, $ttl);

                return ['throttled' => false, 'value' => $result];
            });
        } catch (LockTimeoutException) {
            // Another request is still fetching. Prefer its result: re-read
            // once — if it landed, serve it; otherwise fail soft (null) WITHOUT
            // calling the upstream again. A dropped lookup is recoverable on
            // the next request; a duplicate request risks Nominatim's 1 req/s
            // policy turning one slow query into site-wide 429s.
            $cached = $this->readCached($cacheKey);

            /** @var TResult|null */
            return $cached['hit'] ? $cached['value'] : null;
        }

        if ($outcome['throttled']) {
            return null;
        }

        /** @var TResult|null */
        return $outcome['value'];
    }

    /**
     * Take a slot from the app-wide budget of one upstream request per second
     * (Nominatim usage policy), waiting up to SLOT_WAIT_SECONDS for one.
     */
    private function acquireSlot(string $operation): bool
    {
        $deadline = now()->addSeconds(self::SLOT_WAIT_SECONDS);

        while (! $this->takeSlot()) {
            if (! now()->lt($deadline)) {
                Log::warning('geocoding.throttled', [
                    'operation' => $operation,
                    'waited_seconds' => self::SLOT_WAIT_SECONDS,
                ]);

                return false;
            }

            Sleep::for(self::SLOT_POLL_MILLISECONDS)->milliseconds();
        }

        return true;
    }

    /**
     * Check-then-hit is two cache operations; the lock keeps two workers from
     * both finding the same second free in that gap.
     */
    private function takeSlot(): bool
    {
        $lock = Cache::lock(self::SLOT_LOCK, self::SLOT_LOCK_SECONDS);

        try {
            return $lock->block(1, function (): bool {
                if (RateLimiter::tooManyAttempts(self::SLOT_KEY, self::SLOT_MAX_ATTEMPTS)) {
                    return false;
                }

                RateLimiter::hit(self::SLOT_KEY, self::SLOT_DECAY_SECONDS);

                return true;
            }) === true;
        } catch (LockTimeoutException) {
            return false;
        }
    }

    /**
     * Read a cache entry produced by putNullable(). false is the negative
     * sentinel ("known no-result"); arrays are positive hits; anything else
     * (null = miss, or a corrupt entry) is treated as a miss.
     *
     * @return array{hit: bool, value: array<mixed>|null}
     */
    private function readCached(string $cacheKey): array
    {
        $cached = Cache::get($cacheKey);

        if ($cached === false) {
            return ['hit' => true, 'value' => null];
        }

        if (is_array($cached)) {
            /** @var array<mixed> $value */
            $value = $cached;

            return ['hit' => true, 'value' => $value];
        }

        return ['hit' => false, 'value' => null];
    }

    /**
     * @param  array<mixed>|null  $result
     */
    private function putNullable(string $cacheKey, ?array $result, ?int $ttl): void
    {
        Cache::put(
            $cacheKey,
            $result ?? false,
            $result !== null ? ($ttl ?? $this->cacheTtl) : self::NEGATIVE_TTL,
        );
    }

    /**
     * The only place a request leaves for Nominatim. Transport failures, HTTP
     * errors and malformed bodies all come back as null, already logged.
     *
     * @param  array<string, mixed>  $params
     * @return array<mixed>|null the decoded body, or null when the call failed
     */
    private function get(string $operation, string $endpoint, array $params): ?array
    {
        try {
            $response = Http::timeout($this->timeout)
                ->withHeaders(['User-Agent' => $this->userAgent])
                ->get("{$this->baseUrl}/{$endpoint}", $params);
        } catch (ConnectionException $e) {
            // The exception message embeds the effective URI, query string included: never log it.
            Log::warning('geocoding.lookup_failed', [
                'operation' => $operation,
                'reason' => 'connection',
                'curl_error' => self::curlErrorNumber($e),
            ]);

            return null;
        }

        if ($response->failed()) {
            Log::warning('geocoding.lookup_failed', [
                'operation' => $operation,
                'reason' => 'http',
                'status' => $response->status(),
            ]);

            return null;
        }

        $body = $response->json();

        if (! is_array($body)) {
            Log::warning('geocoding.lookup_failed', [
                'operation' => $operation,
                'reason' => 'malformed',
            ]);

            return null;
        }

        return $body;
    }

    /**
     * A Nominatim /search call: every result object, unfiltered.
     *
     * @param  list<string>  $countryCodes  alpha-2 codes for the `countrycodes` parameter
     * @param  Bbox|null  $bbox  restrict results to this box (viewbox + bounded=1)
     * @return list<array<mixed>>|null null when the call failed
     */
    private function results(string $operation, string $query, array $countryCodes, ?array $bbox = null): ?array
    {
        $params = [
            'q' => $query,
            'limit' => self::SEARCH_LIMIT,
            'format' => 'jsonv2',
            'addressdetails' => 1,
            'extratags' => 1,
            'namedetails' => 1,
        ];

        if ($countryCodes !== []) {
            $params['countrycodes'] = implode(',', $countryCodes);
        }

        if ($bbox !== null) {
            $params['viewbox'] = sprintf('%.6F,%.6F,%.6F,%.6F', $bbox['minLng'], $bbox['minLat'], $bbox['maxLng'], $bbox['maxLat']);
            $params['bounded'] = 1;
        }

        $body = $this->get($operation, 'search', $params);

        if ($body === null) {
            return null;
        }

        $results = [];

        foreach ($body as $result) {
            if (is_array($result)) {
                $results[] = $result;
            }
        }

        return $results;
    }

    /**
     * The city in a Nominatim result, or null when the result is not a
     * city-level object (zoom=10 resolves a point to one; a borough, a POI or
     * an error body is never one).
     *
     * @param  array<mixed>|null  $result
     * @return City|null
     */
    private function cityOf(?array $result): ?array
    {
        if ($result === null || ! in_array($result['addresstype'] ?? null, self::CITY_ADDRESS_TYPES, true)) {
            return null;
        }

        return $this->cityResult($result);
    }

    /**
     * A result reduced to its city identity (the City shape).
     *
     * @param  array<mixed>  $result  one Nominatim jsonv2 result
     * @return City|null null when Nominatim did not return an identifiable, locatable object
     */
    private function cityResult(array $result): ?array
    {
        $osmType = $result['osm_type'] ?? null;
        $osmId = $result['osm_id'] ?? null;
        $lat = $result['lat'] ?? null;
        $lon = $result['lon'] ?? null;
        $name = $result['name'] ?? null;
        $category = $result['category'] ?? null;
        $address = $result['address'] ?? null;
        $countryCode = is_array($address) ? ($address['country_code'] ?? null) : null;
        $extratags = $result['extratags'] ?? null;
        $wikidata = is_array($extratags) ? ($extratags['wikidata'] ?? null) : null;
        $namedetails = $result['namedetails'] ?? null;

        if (! is_string($osmType) || $osmType === '' || ! (is_int($osmId) || (is_string($osmId) && ctype_digit($osmId))) || ! is_numeric($lat) || ! is_numeric($lon)) {
            return null;
        }

        return [
            'osm_type' => $osmType,
            'osm_id' => (int) $osmId,
            'osm_class' => is_string($category) ? $category : '',
            'wikidata_id' => is_string($wikidata) && $wikidata !== '' ? $wikidata : null,
            'name' => is_string($name) ? $name : '',
            'names' => self::namesOf(is_array($namedetails) ? $namedetails : []),
            'country_code' => Country::upgradeToAlpha3(is_string($countryCode) ? $countryCode : null),
            'latitude' => (float) $lat,
            'longitude' => (float) $lon,
        ];
    }

    /**
     * Every city-level object of a Nominatim body, or null when there is
     * none or the body is null (a failed call).
     *
     * @param  array<mixed>|null  $body
     * @return list<City>|null
     */
    private function cityList(?array $body): ?array
    {
        if ($body === null) {
            return null;
        }

        $cities = [];

        foreach ($body as $result) {
            if (is_array($result)) {
                $city = $this->cityOf($result);

                if ($city !== null) {
                    $cities[] = $city;
                }
            }
        }

        return $cities === [] ? null : $cities;
    }

    /**
     * What a result is called in each supported language: its `name:<locale>`
     * from namedetails, or its local `name` where that language has no entry
     * of its own — a town that is simply "Marl" everywhere.
     *
     * @param  array<mixed>  $namedetails
     * @return array<string, string>
     */
    private static function namesOf(array $namedetails): array
    {
        $local = $namedetails['name'] ?? null;
        $locales = config('app.available_locales');
        $names = [];

        foreach (is_array($locales) ? $locales : [] as $locale) {
            if (! is_string($locale) || $locale === '') {
                continue;
            }

            $name = $namedetails['name:'.$locale] ?? null;

            if (! is_string($name) || trim($name) === '') {
                $name = $local;
            }

            if (is_string($name) && trim($name) !== '') {
                $names[$locale] = mb_substr(trim($name), 0, self::NAME_MAX_LENGTH);
            }
        }

        return $names;
    }

    /**
     * A result reduced to the Place shape: the city identity plus what a host
     * needs to tell candidates apart (display name, address, address type).
     *
     * place_id comes along for one reason only: matching existing rows by the
     * legacy key (D357). It never decides the identity of a new row.
     *
     * @param  array<mixed>  $result  one Nominatim jsonv2 result
     * @return Place|null
     */
    private function placeResult(array $result): ?array
    {
        $city = $this->cityResult($result);

        if ($city === null || trim($city['name']) === '') {
            // A venue is a named place (D357). An address-level object — a
            // building, a house number — comes back without a name (an
            // address search answers mostly with those), and its object is
            // shared by every venue at that address: nobody's identity. The
            // intake refuses a candidate without a name, so offering one is
            // a dead end — chosen, then refused at the save.
            return null;
        }

        $rawAddress = $result['address'] ?? null;
        $address = [];

        foreach (is_array($rawAddress) ? $rawAddress : [] as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $address[$key] = $value;
            }
        }

        if ($city['country_code'] !== null) {
            $address['country_code'] = $city['country_code'];
        }

        $displayName = $result['display_name'] ?? null;
        $addressType = $result['addresstype'] ?? null;
        $placeId = $result['place_id'] ?? null;

        return [
            'osm_type' => $city['osm_type'],
            'osm_id' => $city['osm_id'],
            'osm_class' => $city['osm_class'],
            'wikidata_id' => $city['wikidata_id'],
            'name' => $city['name'],
            'display_name' => is_string($displayName) ? $displayName : '',
            'latitude' => $city['latitude'],
            'longitude' => $city['longitude'],
            'address' => $address,
            'addresstype' => is_string($addressType) ? $addressType : null,
            'country_code' => $city['country_code'],
            'place_id' => is_int($placeId) || (is_string($placeId) && ctype_digit($placeId)) ? (string) $placeId : null,
        ];
    }

    /**
     * @param  list<array<mixed>>|null  $rows
     * @return list<Place>|null null when nothing came back
     */
    private function placeResults(?array $rows): ?array
    {
        $places = [];

        foreach ($rows ?? [] as $row) {
            $place = $this->placeResult($row);

            if ($place !== null) {
                $places[] = $place;
            }
        }

        return $places === [] ? null : $places;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{lat: float, lng: float, display_name: string, place_id: string, raw: array<int|string, mixed>}|null
     */
    private function fetchGeocode(string $address, array $options): ?array
    {
        $params = array_merge([
            'q' => $address,
            'format' => 'json',
            'limit' => 1,
            'addressdetails' => 1,
        ], $options);

        $results = $this->get('geocode', 'search', $params);

        if ($results === null) {
            return null;
        }

        $first = $results[0] ?? null;

        if (! is_array($first)) {
            Log::info('geocoding.no_result', [
                'operation' => 'geocode',
                'query_length' => mb_strlen($address),
            ]);

            return null;
        }

        return [
            'lat' => is_numeric($lat = $first['lat'] ?? 0) ? (float) $lat : 0.0,
            'lng' => is_numeric($lon = $first['lon'] ?? 0) ? (float) $lon : 0.0,
            'display_name' => is_string($first['display_name'] ?? null) ? $first['display_name'] : '',
            'place_id' => to_string_id($first['place_id'] ?? null),
            'raw' => $first,
        ];
    }

    /**
     * Generate a deterministic cache key for a geocoding request.
     *
     * @param  array<string, mixed>  $options
     */
    private function cacheKey(string $address, array $options = []): string
    {
        $normalized = mb_strtolower(trim($address));
        $encodedOptions = json_encode($options);
        $optionsHash = $options === [] ? '' : ':'.md5($encodedOptions === false ? '' : $encodedOptions);

        return 'geocode:'.md5($normalized).$optionsHash;
    }

    /**
     * A cache key for a search: the normalised query plus everything that
     * narrows it. Hashed, so no typed text sits in a cache key or a lock name.
     *
     * @param  list<string>  $countryCodes
     * @param  Bbox|null  $bbox
     */
    private static function lookupKey(string $prefix, string $query, array $countryCodes, ?array $bbox = null): string
    {
        $encoded = json_encode([mb_strtolower($query), $countryCodes, $bbox]);

        return $prefix.md5(is_string($encoded) ? $encoded : '');
    }

    /**
     * The app's alpha-3 country codes in the form Nominatim's `countrycodes`
     * parameter speaks. Unknown codes are dropped, never guessed.
     *
     * @param  array<int, string>|null  $countryCodes
     * @return list<string>
     */
    private static function nominatimCountryCodes(?array $countryCodes): array
    {
        $codes = [];

        foreach ($countryCodes ?? [] as $code) {
            $alpha2 = Country::toAlpha2($code);

            if ($alpha2 !== null) {
                $codes[] = $alpha2;
            }
        }

        return array_values(array_unique($codes));
    }

    /**
     * Reduce a coordinate before it is sent or cached: the quantised value
     * as a fixed-decimal string.
     */
    private static function quantise(float $value, int $decimals): string
    {
        $rounded = round($value, $decimals);

        // round(-0.001, 2) is -0.0: it would print as "-0.00" and hash apart from "0.00".
        if ($rounded === 0.0) {
            $rounded = 0.0;
        }

        return number_format($rounded, $decimals, '.', '');
    }

    /**
     * The cURL error number from a connection failure, when there is one: a
     * leak-free hint (DNS vs timeout vs TLS) for whoever reads the log.
     */
    private static function curlErrorNumber(ConnectionException $e): ?int
    {
        return preg_match('/\bcURL error (\d+):/', $e->getMessage(), $matches) === 1 ? (int) $matches[1] : null;
    }

    /**
     * A config value that is a non-empty string, or null.
     */
    private static function configString(string $key): ?string
    {
        $value = config($key);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
