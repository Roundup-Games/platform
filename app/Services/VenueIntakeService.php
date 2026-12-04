<?php

namespace App\Services;

use App\Exceptions\VenueCandidateUnavailable;
use App\Models\Location;
use App\Models\User;
use App\Support\Country;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * The venue intake: the only creator of venue rows (D357, D358; M086/S05).
 *
 * A host never creates a place by searching. The picker searches, the host
 * picks, and only when the parent form saves does this service write a row:
 *
 *  - searchPlaceCandidates() — ONE geocoder search; the candidates go back to
 *    the picker to be shown, never to the client as data;
 *  - storeCandidates() — the one candidate the host chose is kept server-side
 *    under a random key bound to the member; the client holds only the key;
 *  - resolveOrCreatePlace() — called from inside the parent's save. The
 *    candidate behind the key is matched against EVERY row, tombstones
 *    included, in the order that decides an identity (D357):
 *      1. the OSM triple (osm_type, osm_id, osm_class);
 *      2. the legacy Nominatim place_id, when the candidate carries one;
 *      3. exact name, address and city — case- and whitespace-insensitive.
 *    A matched tombstone resolves to its survivor and never creates a row.
 *    A matched row takes what it lacks of the candidate — its identity, so
 *    the next search finds it at step 1, and the coordinates a place typed
 *    by hand never had. No match creates one suggested row with
 *    source 'venue'; it is never public until an admin, a proposal or a claim
 *    verifies it.
 *
 * An empty candidate list with a typed name is the "the geocoder found
 * nothing, use this name as entered" case: a place without coordinates, not an
 * error. Without any name nothing is written.
 *
 * The only network step is the hub link: a created row with coordinates, or a
 * matched row with coordinates and no hub, is linked through
 * CityRegistryService::linkToCity() (D366 — never a model event). A hub link
 * that fails is logged and never fails the save.
 *
 * Two saves resolving the same candidate at once both end on one row: the
 * partial unique index on the OSM triple is the guard, and a lost race is
 * resolved by reading the row that won.
 *
 * Log lines carry ids and the match basis — never a name or an address.
 *
 * @phpstan-import-type Place from GeocodingService
 *
 * @phpstan-type Candidate Place
 * @phpstan-type Identity array{osm_type: string, osm_id: int, osm_class: string, wikidata_id: string|null}
 * @phpstan-type Facts array{identity: Identity|null, place_id: string|null, name: string, address: string|null, city: string|null, postal_code: string|null, country: string|null, latitude: float|null, longitude: float|null}
 * @phpstan-type Match array{row: Location, basis: 'identity'|'place_id'|'name_address'}
 */
class VenueIntakeService
{
    /** The source of every row this service creates. */
    public const SOURCE = 'venue';

    /** How long a candidate list outlives the search that produced it. */
    public const CANDIDATE_TTL_SECONDS = 1800;

    private const CANDIDATE_KEY_PREFIX = 'venue-candidate:';

    private const MATCH_IDENTITY = 'identity';

    private const MATCH_PLACE_ID = 'place_id';

    private const MATCH_NAME_ADDRESS = 'name_address';

    public function __construct(
        private readonly GeocodingService $geocoding,
        private readonly CityRegistryService $registry,
    ) {}

    /**
     * Find the places a host may pick from: one geocoder search, nothing else.
     *
     * The query is "name, address, city" — every part that is present, in
     * that order — restricted to the country when one is given (ISO alpha-3,
     * the form the app stores; an alpha-2 code is upgraded). The geocoder
     * caches, throttles and fails soft: a failed or dropped lookup comes back
     * as an empty list, which the picker turns into "use this name as entered".
     *
     * @param  string|null  $countryCode  ISO alpha-3 country code, or null to search everywhere
     * @param  User|null  $host  the member searching; recorded in the search log line and nothing else
     * @return list<Candidate>
     */
    public function searchPlaceCandidates(string $name, ?string $address, ?string $city, ?string $countryCode, ?User $host = null): array
    {
        $parts = array_map(
            static fn (?string $part): string => trim((string) $part),
            [$name, $address, $city],
        );

        $query = implode(', ', array_filter($parts, static fn (string $part): bool => $part !== ''));

        $country = Country::upgradeToAlpha3($countryCode);

        $candidates = $this->geocoding->searchPlaces($query, $country === null ? null : [$country]);

        Log::info('venue_intake.search', [
            'user_id' => $host?->getKey(),
            'candidate_count' => count($candidates),
        ]);

        return $candidates;
    }

    /**
     * Keep a candidate list server-side and hand back the only thing a client
     * may hold: a random 128-bit key. The list lives 30 minutes and is bound
     * to the member it was stored for.
     *
     * Pass the ONE candidate the host chose (a one-element list);
     * resolveOrCreatePlace() resolves the first entry. An empty list is a
     * valid stored value — the "nothing matched, keep the typed text" case.
     *
     * @param  list<Candidate>  $candidates
     */
    public function storeCandidates(array $candidates, ?string $userId = null): string
    {
        $key = self::CANDIDATE_KEY_PREFIX.bin2hex(random_bytes(16));

        Cache::put($key, [
            'user_id' => $userId,
            'candidates' => array_values(array_filter($candidates, self::isCandidate(...))),
        ], self::CANDIDATE_TTL_SECONDS);

        return $key;
    }

    /**
     * The candidates a key names, or null when the key is unknown, expired or
     * was issued to another member. An empty list comes back as [].
     *
     * A list stored without a member is unbound (anyone presenting the key may
     * resolve it); one stored for a member is refused to everyone else.
     *
     * @return list<Candidate>|null
     */
    public function candidate(string $key, ?string $userId = null): ?array
    {
        if (! str_starts_with($key, self::CANDIDATE_KEY_PREFIX)) {
            return null;
        }

        $stored = Cache::get($key);

        if (! is_array($stored) || ! is_array($stored['candidates'] ?? null)) {
            return null;
        }

        $owner = $stored['user_id'] ?? null;

        if ($owner !== null && $owner !== $userId) {
            return null;
        }

        /** @var list<Candidate> */
        return array_values(array_filter($stored['candidates'], self::isCandidate(...)));
    }

    /**
     * A value shaped like a geocoder Place. The cache is the one place the
     * service reads data it did not just produce, so the shape is checked
     * there and trusted everywhere else.
     */
    private static function isCandidate(mixed $value): bool
    {
        if (! is_array($value)) {
            return false;
        }

        $osmType = $value['osm_type'] ?? null;
        $osmId = $value['osm_id'] ?? null;

        return is_string($osmType) && $osmType !== ''
            && (is_int($osmId) || (is_string($osmId) && ctype_digit($osmId)))
            && is_string($value['osm_class'] ?? null)
            && is_string($value['name'] ?? null)
            && is_array($value['address'] ?? null)
            && is_numeric($value['latitude'] ?? null)
            && is_numeric($value['longitude'] ?? null);
    }

    /**
     * The venue a host's choice stands for — found by identity, legacy key or
     * exact name and address, or created as one suggested row. Call it when
     * the parent (game, campaign, event) saves, inside its transaction. The
     * log lines about a resolution follow the commit: a save that is rolled
     * back afterwards leaves no "created" line for a row that does not exist.
     *
     * @throws VenueCandidateUnavailable when the key is unknown, expired or foreign — nothing is written
     * @throws InvalidArgumentException when there is no name to give a row — nothing is written
     */
    public function resolveOrCreatePlace(string $key, ?User $host = null, ?string $fallbackName = null, ?string $fallbackAddress = null): Location
    {
        $userId = $host === null ? null : to_string_id($host->getKey());

        $candidates = $this->candidate($key, $userId) ?? throw VenueCandidateUnavailable::forKey();

        $candidate = $candidates[0] ?? null;

        $facts = $candidate === null
            ? self::typedTextFacts($fallbackName, $fallbackAddress)
            : self::factsOf($candidate);

        if ($facts['name'] === '') {
            throw new InvalidArgumentException('A venue is never created without a place name.');
        }

        $match = $this->findMatch($facts);
        $basis = $match['basis'] ?? null;
        $tombstoneId = null;
        $location = null;

        if ($match !== null) {
            $location = self::survivorOf($match['row']);
            $tombstoneId = $location->is($match['row']) ? null : $match['row']->getKey();
        }

        $created = false;
        $identityClaimed = false;
        $placed = false;

        try {
            // Each write sits in a savepoint: a unique violation must not
            // poison the caller's transaction.
            if ($location === null) {
                /** @var Location $row */
                $row = DB::transaction(fn () => $this->createSuggestedRow($facts));
                $location = $row;
                $created = true;
            } else {
                // What a matched row still lacks of the candidate: its
                // identity, or the coordinates a typed place never had.
                $adoption = self::adoptionFor($location, $facts);

                if ($adoption !== []) {
                    $identityClaimed = isset($adoption['osm_id']);
                    $placed = isset($adoption['latitude']);

                    DB::transaction(fn () => $this->adopt($location, $adoption));
                }
            }
        } catch (UniqueConstraintViolationException $e) {
            // Lost a race: another save gave a live row this identity between
            // the match and the write. That row is committed now (the index
            // waited for it) — use it.
            $rival = $facts['identity'] === null ? null : $this->findByIdentity($facts['identity']);

            if ($rival === null) {
                throw $e;
            }

            $location = self::survivorOf($rival);
            $created = false;
            $identityClaimed = false;
            $placed = false;
            $basis = self::MATCH_IDENTITY;
            $tombstoneId = $location->is($rival) ? null : $rival->getKey();
        }

        // After the caller's commit, and outside any transaction — see linkToHub().
        if (self::hasCoordinates($location) && ($created || $location->city_id === null)) {
            DB::afterCommit(fn () => $this->linkToHub($location));
        }

        $ids = ['location_id' => $location->getKey(), 'user_id' => $userId];

        if ($created) {
            $this->logAfterCommit('venue_intake.created', [
                ...$ids,
                'basis' => $candidate === null ? 'typed_text' : 'candidate',
                'has_identity' => $facts['identity'] !== null,
                'has_coordinates' => self::hasCoordinates($location),
            ]);

            if ($candidate === null) {
                $this->logAfterCommit('venue_intake.fallback_no_coordinates', $ids);
            }
        } else {
            $this->logAfterCommit('venue_intake.resolved', [
                ...$ids,
                'basis' => $basis,
                'tombstone_id' => $tombstoneId,
                'identity_claimed' => $identityClaimed,
                'coordinates_adopted' => $placed,
            ]);
        }

        return $location;
    }

    /**
     * Write a line about a resolution once the caller's transaction has
     * committed. The intake runs inside the parent's save, and a save that is
     * refused afterwards (the agreement lock, a rolled-back edit) takes a new
     * row back with it: the line must not outlive the row. Outside a
     * transaction the line is written at once.
     *
     * @param  array<string, mixed>  $context
     */
    private function logAfterCommit(string $message, array $context): void
    {
        DB::afterCommit(fn () => Log::info($message, $context));
    }

    /**
     * The row a place already has, in the order that decides (D357): the OSM
     * triple, the legacy place_id, then exact normalised name, address and
     * city. Every step reads past the `unmerged` scope, so a tombstone is
     * matched and never duplicated; among several rows a live one wins, then
     * the oldest.
     *
     * @param  Facts  $facts
     * @return Match|null
     */
    private function findMatch(array $facts): ?array
    {
        $identity = $facts['identity'];

        if ($identity !== null) {
            $row = $this->everyRow()
                ->where('locations.osm_type', $identity['osm_type'])
                ->where('locations.osm_id', $identity['osm_id'])
                ->where('locations.osm_class', $identity['osm_class'])
                ->first();

            if ($row !== null) {
                return ['row' => $row, 'basis' => self::MATCH_IDENTITY];
            }
        }

        if ($facts['place_id'] !== null) {
            $row = $this->everyRow()->where('locations.place_id', $facts['place_id'])->first();

            if ($row !== null) {
                return ['row' => $row, 'basis' => self::MATCH_PLACE_ID];
            }
        }

        // Each comparison lower-cases its side and collapses whitespace;
        // null, empty and blank are one value. normalise() is the PHP twin.
        $row = $this->everyRow()
            ->whereRaw("lower(btrim(regexp_replace(coalesce(locations.name, ''), '\\s+', ' ', 'g'))) = ?", [self::normalise($facts['name'])])
            ->whereRaw("lower(btrim(regexp_replace(coalesce(locations.address, ''), '\\s+', ' ', 'g'))) = ?", [self::normalise($facts['address'])])
            ->whereRaw("lower(btrim(regexp_replace(coalesce(locations.city, ''), '\\s+', ' ', 'g'))) = ?", [self::normalise($facts['city'])])
            ->first();

        if ($row !== null) {
            return ['row' => $row, 'basis' => self::MATCH_NAME_ADDRESS];
        }

        return null;
    }

    /**
     * The live row carrying an identity, tombstones included.
     *
     * @param  Identity  $identity
     */
    private function findByIdentity(array $identity): ?Location
    {
        return $this->everyRow()
            ->where('locations.osm_type', $identity['osm_type'])
            ->where('locations.osm_id', $identity['osm_id'])
            ->where('locations.osm_class', $identity['osm_class'])
            ->first();
    }

    /**
     * Every location row, tombstones included; live rows first, then the oldest.
     *
     * @return Builder<Location>
     */
    private function everyRow(): Builder
    {
        return Location::withoutGlobalScope('unmerged')
            ->orderByRaw('(locations.merged_into_id IS NULL) DESC')
            ->orderBy('locations.created_at');
    }

    /**
     * The venue a matched row stands for: itself, or — for a tombstone — the
     * end of its chain. A tombstone that resolves to nothing is an error, not
     * a licence to create a duplicate.
     */
    private static function survivorOf(Location $row): Location
    {
        if (! $row->isMerged()) {
            return $row;
        }

        return $row->mergeSurvivor()
            ?? throw new RuntimeException('A merged venue resolves to no surviving venue.');
    }

    /**
     * One suggested row: what the candidate fixed, nothing else (no slug, no
     * verification — those are the admin, proposal and claim paths).
     *
     * @param  Facts  $facts
     */
    private function createSuggestedRow(array $facts): Location
    {
        $identity = $facts['identity'];

        return Location::create(array_filter([
            'name' => $facts['name'],
            'address' => $facts['address'],
            'city' => $facts['city'],
            'postal_code' => $facts['postal_code'],
            'country' => $facts['country'],
            'latitude' => $facts['latitude'],
            'longitude' => $facts['longitude'],
            'osm_type' => $identity['osm_type'] ?? null,
            'osm_id' => $identity['osm_id'] ?? null,
            'osm_class' => $identity['osm_class'] ?? null,
            'wikidata_id' => $identity['wikidata_id'] ?? null,
            'source' => self::SOURCE,
        ], fn (mixed $value): bool => $value !== null));
    }

    /**
     * What a matched row takes from the candidate: the identity when the row
     * has none, so the next search finds it at the first step; and, for a
     * place that was typed by hand and so saved without coordinates, the
     * coordinates with the postal code and the country — and the city when
     * the row has none — so the place is found by proximity and linked to its
     * hub from now on. The name and the address stay as they are: the match
     * was exact on those.
     *
     * @param  Facts  $facts
     * @return array<string, mixed>
     */
    private static function adoptionFor(Location $location, array $facts): array
    {
        $adoption = [];

        if ($facts['identity'] !== null && $location->osm_id === null) {
            $adoption = $facts['identity'];
        }

        if (! self::hasCoordinates($location) && $facts['latitude'] !== null && $facts['longitude'] !== null) {
            $adoption = [
                ...$adoption,
                ...array_filter([
                    'latitude' => $facts['latitude'],
                    'longitude' => $facts['longitude'],
                    'postal_code' => self::whenBlank($location->postal_code, $facts['postal_code']),
                    'country' => self::whenBlank($location->country, $facts['country']),
                    'city' => self::whenBlank($location->city, $facts['city']),
                ], fn (mixed $value): bool => $value !== null),
            ];
        }

        return $adoption;
    }

    /**
     * Write what a matched row adopts from a candidate.
     *
     * @param  array<string, mixed>  $adoption
     */
    private function adopt(Location $location, array $adoption): void
    {
        $location->forceFill($adoption)->save();
    }

    /**
     * The candidate's value when the row's is blank, else null (nothing to write).
     */
    private static function whenBlank(?string $current, ?string $candidate): ?string
    {
        return $current === null || trim($current) === '' ? $candidate : null;
    }

    /**
     * Link a place to its hub — the only network step, and a best-effort one:
     * a failed link is logged and leaves the place saved without a hub. The
     * next intake on the same row links it again.
     *
     * Runs once the caller's transaction has committed, and outside any
     * transaction, for two reasons. The link can wait up to three seconds
     * for a geocoder slot and then call it: none of that belongs inside the
     * save's transaction, which would hold its locks and its connection
     * throughout. And the registry's recovery from a lost race needs plain
     * statements: a second save resolving a new city at the same instant
     * gets a unique violation on its INSERT and re-reads the row that won
     * (CityRegistryService::findOrCreateCanonical) — inside a transaction
     * the failed INSERT would have aborted it, and the re-read would fail.
     * DB::afterCommit() runs at once when no transaction is open, and drops
     * the link with a save that is rolled back.
     */
    private function linkToHub(Location $location): void
    {
        try {
            $this->registry->linkToCity($location);
        } catch (Throwable $e) {
            Log::warning('venue_intake.hub_link_failed', [
                'location_id' => $location->getKey(),
                'exception' => $e::class,
            ]);
        }
    }

    /**
     * What a candidate fixes on a row: its identity, the legacy key, the name,
     * and the address composed from Nominatim's address parts (road plus
     * house number; the city is the first city-level part present).
     *
     * @param  Candidate  $candidate
     * @return Facts
     */
    private static function factsOf(array $candidate): array
    {
        $address = $candidate['address'];

        $road = self::text($address['road'] ?? null);
        $number = self::text($address['house_number'] ?? null);

        return [
            'identity' => self::identityOf($candidate),
            'place_id' => self::text($candidate['place_id']),
            'name' => self::text($candidate['name']) ?? '',
            'address' => match (true) {
                $road === null => $number,
                $number === null => $road,
                default => "{$road} {$number}",
            },
            'city' => self::text($address['city'] ?? null)
                ?? self::text($address['town'] ?? null)
                ?? self::text($address['village'] ?? null)
                ?? self::text($address['municipality'] ?? null),
            'postal_code' => self::text($address['postcode'] ?? null),
            'country' => self::text($candidate['country_code']),
            'latitude' => $candidate['latitude'],
            'longitude' => $candidate['longitude'],
        ];
    }

    /**
     * What a host typed when the geocoder found nothing: a name, a street
     * address, the city when one was typed, and no identity or coordinates.
     *
     * The pickers fold the typed city into the address text ("Torstraße 1,
     * Berlin"): the row keeps them apart, the way a geocoder candidate
     * carries them, so the next candidate for the place matches the typed row
     * instead of creating a second one. The last comma-separated part is the
     * city; an address with no comma has none. The text is a label, never an
     * identity (D357): a split that guesses wrong costs a match, never one.
     *
     * @return Facts
     */
    private static function typedTextFacts(?string $name, ?string $address): array
    {
        $address = self::text($address);
        $city = null;

        if ($address !== null && preg_match('/^(.+),\s*([^,]+)$/u', $address, $parts) === 1) {
            $address = self::text($parts[1]);
            $city = self::text($parts[2]);
        }

        return [
            'identity' => null,
            'place_id' => null,
            'name' => self::text($name) ?? '',
            'address' => $address,
            'city' => $city,
            'postal_code' => null,
            'country' => null,
            'latitude' => null,
            'longitude' => null,
        ];
    }

    /**
     * The identity a candidate carries, in the stored form: osm_type as its
     * first letter (N, W or R), the OSM id, the class and the Wikidata Q-id.
     *
     * @param  Candidate  $candidate
     * @return Identity
     */
    private static function identityOf(array $candidate): array
    {
        $wikidataId = $candidate['wikidata_id'];

        return [
            'osm_type' => Str::upper(Str::substr($candidate['osm_type'], 0, 1)),
            'osm_id' => $candidate['osm_id'],
            'osm_class' => $candidate['osm_class'],
            'wikidata_id' => $wikidataId !== null && $wikidataId !== '' && mb_strlen($wikidataId) <= 16 ? $wikidataId : null,
        ];
    }

    /**
     * A stored value with its surrounding whitespace gone; null, empty and
     * blank are all null.
     */
    private static function text(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * Lower-case with every run of whitespace reduced to one space; null,
     * empty and blank are all ''. The SQL twin of this is in findMatch().
     */
    private static function normalise(?string $value): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim((string) $value)) ?? '';

        return mb_strtolower($collapsed);
    }

    private static function hasCoordinates(Location $location): bool
    {
        return $location->latitude !== null && $location->longitude !== null;
    }
}
