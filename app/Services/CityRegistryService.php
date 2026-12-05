<?php

namespace App\Services;

use App\Exceptions\CityIdentityConflict;
use App\Models\City;
use App\Models\CityAlias;
use App\Models\CityCell;
use App\Models\Location;
use App\Support\CityNormalizer;
use App\Support\Country;
use App\Support\LocalizedName;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * The single write authority for city registry identity (D171, D359).
 *
 * A hub is one canonical city: the OpenStreetMap administrative object a
 * reverse lookup resolves to, identified by its OSM triple and carrying its
 * Wikidata id and centroid. Typed text is only the search query that leads
 * to such an object — nothing here derives a city from a string.
 *
 * Three entry points, each an explicit call. No model event reaches this
 * service or the geocoder (D366):
 *
 *  - findOrCreateCanonical() — the registry row of one resolved object;
 *  - resolveForCell() — the cell-to-city cache in front of the geocoder;
 *  - linkToCity() — what an intake flow calls to link a Location.
 *
 * findOrCreateCanonical() resolves an object in this order:
 *
 *  1. a row with the same OSM triple is that city;
 *  2. a legacy row (no identity) whose slug is the slug of the lookup name
 *     and whose country is the lookup's country is claimed: identity and
 *     centroid are filled in, slug and curation stay;
 *  3. otherwise a row is created. Its slug comes from SlugService::unique():
 *     the bare slug of the name while no row holds it, else the bare slug
 *     plus the OSM id — never a counter that depends on arrival order.
 *
 * Two processes resolving one object at once both end on one row: a unique
 * violation re-reads the survivor. Never two rows for one OSM object.
 *
 * adoptCanonical() is the one claim that matches nothing: the caller has
 * settled which row is the lookup's city (the one-time rebuild command,
 * D359), so the row's country is corrected rather than respected. The
 * interactive claim above and this one fill a row through the same filler.
 *
 * Every claim and every creation also gives the row its names per language
 * (D390, cities.display_name) and teaches the alias book what OpenStreetMap
 * calls the city — its local name and each translation — so a typed
 * translation finds the row in the registry without a request. A language
 * the row already names is never overwritten: what an admin curated wins.
 * fillLocalizedName() is the catch-up for rows identified before the names
 * came along. searchByName() compares typed text with the registry name and
 * every display name alike.
 *
 * @phpstan-type CanonicalIdentity array{osm_type: string, osm_id: int, osm_class: string, wikidata_id: string|null, name: string, names: array<string, string>, country_code: string|null, latitude: float, longitude: float, slug: string}
 */
class CityRegistryService
{
    /** Length of the region prefix recorded on a city: the start of its centroid's geohash_4. */
    public const CLUSTER_GEOHASH_PREFIX_LENGTH = 3;

    /** Length of a cell of the cell-to-city cache (city_cells.geohash). */
    private const CELL_LENGTH = 5;

    /** Length of the geohash recorded on a city: its centroid's cell. */
    private const CENTROID_GEOHASH_LENGTH = 4;

    /** How often a resolution is retried after a unique violation (a lost race). */
    private const RESOLVE_ATTEMPTS = 3;

    /** Shorter typed text is not a city search. */
    private const SEARCH_MIN_LENGTH = 2;

    public function __construct(
        private readonly CityDirectoryService $cityDirectory,
        private readonly GeocodingService $geocoding,
        private readonly SeoCacheService $seoCache,
        private readonly CityAliasService $aliases,
    ) {}

    /**
     * The registry row of the city a lookup resolved to: found by its OSM
     * triple, a legacy row claimed, or a new row — in that order.
     *
     * @param  array<string, mixed>  $lookup  one element of what GeocodingService::reverseCity() or GeocodingService::searchCities() returns
     *
     * @throws InvalidArgumentException when the lookup carries no identifiable, locatable object
     */
    public function findOrCreateCanonical(array $lookup): City
    {
        $city = self::identityOf($lookup);

        // Each attempt is a sequence of plain statements. A failed INSERT
        // aborts a Postgres transaction, so the re-read after a lost race
        // must not sit inside one.
        for ($attempt = 1; ; $attempt++) {
            $existing = $this->findByTriple($city);

            if ($existing !== null) {
                return $existing;
            }

            try {
                $legacy = $this->claimableLegacyRow($city);

                if ($legacy !== null) {
                    return $this->adoptIdentity($legacy, $city);
                }

                return $this->createCanonical($this->slugFor($city), $city);
            } catch (UniqueConstraintViolationException $e) {
                // Another process gave this object a row (or took this slug)
                // between the read and the write: read again, with a slug
                // recomputed against whatever now exists.
                if ($attempt >= self::RESOLVE_ATTEMPTS) {
                    throw $e;
                }
            }
        }
    }

    /**
     * The registry row that carries the identity of a lookup, or null when
     * no row does — the read behind any claim, so a caller can tell what
     * stands in the way of one before it writes anything.
     *
     * @param  array<string, mixed>  $lookup  one element of what GeocodingService::reverseCity() or GeocodingService::searchCities() returns
     *
     * @throws InvalidArgumentException when the lookup carries no identifiable, locatable object
     */
    public function findCanonical(array $lookup): ?City
    {
        return $this->findByTriple(self::identityOf($lookup));
    }

    /**
     * Cities by name over our own registry: the normalised exact match (and
     * alias rules) first, then trigram similarity against the registry name
     * and the names per language — never the geocoder. The
     * one name search every surface that turns typed text into a hub runs
     * (the area screen's combobox, the guest browse city), so the tiers
     * cannot drift apart. Read-only: nothing here writes a row.
     *
     * @return Collection<int, City> at most $limit rows, best match first; empty for a query under two characters
     */
    public function searchByName(string $query, int $limit = 8): Collection
    {
        $query = trim($query);

        if (mb_strlen($query) < self::SEARCH_MIN_LENGTH) {
            return new Collection;
        }

        // Tier 1 + 2: alias rules and the normalized-exact slug ("Muenchen" -> München).
        $key = CityNormalizer::key($query);
        $aliasIds = $key !== ''
            ? CityAlias::query()->where('normalized_key', $key)->pluck('city_id')->filter(fn ($id): bool => is_string($id))->values()->all()
            : [];

        $exact = $key === ''
            ? new Collection
            : City::query()
                ->where('hidden', false)
                ->where(function ($builder) use ($key, $aliasIds): void {
                    if ($aliasIds !== []) {
                        $builder->whereKey($aliasIds);
                    }

                    $builder->orWhere('slug', $key);
                })
                ->orderBy('city')
                ->limit($limit)
                ->get();

        if ($exact->count() >= $limit) {
            return $exact->values();
        }

        // Typed text is compared with the registry name and with every
        // language's display name alike: "Münc" is as close to "München" as
        // "Muni" is to "Munich" (D390). The rough match lets the planner use
        // the trigram indexes; the exact score decides. The SQL is
        // code-controlled (column names from validated language codes); the
        // typed text never enters it — it travels as a binding.
        $nameParams = array_fill(0, count(self::nameColumns()), $query);

        /** @var literal-string $similarity */
        $similarity = self::nameSimilarity();
        /** @var literal-string $roughMatch */
        $roughMatch = self::nameRoughMatch();

        $similar = City::query()
            ->select('cities.*')
            ->selectRaw($similarity.' AS sim', $nameParams)
            ->where('hidden', false)
            ->whereRaw('('.$roughMatch.')', $nameParams)
            ->whereRaw($similarity.' >= 0.35', $nameParams)
            ->when($exact->isNotEmpty(), fn ($builder) => $builder->whereKeyNot($exact->modelKeys()))
            ->orderByDesc('sim')
            ->limit($limit - $exact->count())
            ->get();

        return $exact->concat($similar)->values();
    }

    /**
     * Give a registry row that carries no identity yet the identity of a
     * lookup — the rebuild command's claim (D359). Unlike the interactive
     * claim in findOrCreateCanonical() nothing is matched here: the caller
     * has settled that this row IS the city the lookup resolved to, so the
     * row's country — wrong on every production row that was keyed on a
     * region — is corrected rather than respected. Identity, country,
     * centroid, geohash_4 and region_prefix are filled exactly as the
     * interactive claim fills them; slug, name, curation and SEO stay.
     *
     * Refused, and nothing written, when the row already carries an
     * identity or another row owns the lookup's OSM triple: the registry
     * never holds two rows for one object.
     *
     * @param  array<string, mixed>  $lookup  one element of what GeocodingService::reverseCity() or GeocodingService::searchCities() returns
     *
     * @throws CityIdentityConflict when the row already carries an identity or another row owns the lookup's OSM triple
     * @throws InvalidArgumentException when the lookup carries no identifiable, locatable object or the row was deleted
     */
    public function adoptCanonical(City $legacy, array $lookup): City
    {
        $city = self::identityOf($lookup);

        // Database truth on both counts: the caller's instance can be
        // stale (a merge re-points rows with a mass update).
        $row = $legacy->fresh() ?? throw new InvalidArgumentException('Only a saved city row can be given a canonical identity.');

        if ($row->hasCanonicalIdentity()) {
            throw CityIdentityConflict::rowAlreadyCanonical($row->slug);
        }

        $owner = $this->findByTriple($city);

        if ($owner !== null) {
            throw CityIdentityConflict::objectOwnedBy($owner->slug);
        }

        return $this->adoptIdentity($row, $city);
    }

    /**
     * The canonical city of a geohash-5 cell, or null when the cell could
     * not be resolved.
     *
     * city_cells answers first: a cell that was resolved once never costs
     * another request. On a miss the cell's centre — coarse by
     * construction, never a precise position (D360) — is reverse-geocoded
     * to one OSM object, findOrCreateCanonical() maps that object to a row,
     * and the mapping is stored.
     *
     * Soft-fail: when the geocoder answers nothing or throws, the cell is
     * logged as cityhub.resolve_failed — the cell string is the only
     * location data in the line — and nothing is stored. The caller links
     * nothing; the next attempt tries again.
     *
     * @throws InvalidArgumentException when the cell is not five base-32 characters
     */
    public function resolveForCell(string $cell): ?City
    {
        if (strlen($cell) !== self::CELL_LENGTH) {
            throw new InvalidArgumentException('A cell of the city cache is a 5-character geohash.');
        }

        $mapped = CityCell::query()->find($cell)?->city;

        if ($mapped !== null) {
            return $mapped;
        }

        $centre = Geohash::cellCentre($cell);

        try {
            $lookup = $this->geocoding->reverseCity($centre['lat'], $centre['lng']);
        } catch (Throwable $e) {
            $this->logResolveFailed($cell, 'exception', $e);

            return null;
        }

        if ($lookup === null) {
            $this->logResolveFailed($cell, 'no_result');

            return null;
        }

        $city = $this->findOrCreateCanonical($lookup);

        // Through the relation, and createOrFirst: two processes resolving
        // one cell at once both land on the same row.
        $city->cells()->createOrFirst(['geohash' => $cell]);

        return $city;
    }

    /**
     * Link a location to the canonical city of the cell its coordinates lie
     * in — the call an intake flow makes (D366). Besides a merge, this is
     * the only writer of locations.city_id.
     *
     * Without coordinates there is nothing to resolve from: no request, no
     * write. A cell that does not resolve links nothing (the failure is
     * logged by resolveForCell()). A link that is already correct writes
     * nothing. Otherwise exactly the foreign key changes — a mass update,
     * so no model event runs — and the in-memory instance is kept in step.
     * The caches a location moving between hubs invalidates are flushed:
     * both hub summaries (as the old relink did) and the cities sitemap,
     * which a Location save would have flushed through CityHubCacheObserver.
     *
     * Returns the hub the location is linked to now, or null when there was
     * nothing to resolve from (no coordinates) or the cell did not resolve —
     * so a caller can report an unresolved link even on a location that was
     * already linked and stays as it is.
     *
     * @throws InvalidArgumentException when the location was never saved
     */
    public function linkToCity(Location $location): ?City
    {
        if (! $location->exists) {
            throw new InvalidArgumentException('Only a saved location can be linked to a city.');
        }

        if ($location->latitude === null || $location->longitude === null) {
            return null;
        }

        $cell = Geohash::tilePrefix((float) $location->latitude, (float) $location->longitude, self::CELL_LENGTH);
        $city = $this->resolveForCell($cell);

        if ($city === null) {
            return null;
        }

        // Database truth: the in-memory city_id can be stale (a merge
        // re-points rows with a mass update).
        $previousId = Location::query()->whereKey($location->id)->value('city_id');

        $location->setAttribute('city_id', $city->id);
        $location->syncOriginalAttributes('city_id');
        $location->unsetRelation('city');

        if ($previousId === $city->id) {
            return $city;
        }

        Location::query()->whereKey($location->id)->update(['city_id' => $city->id]);

        $this->flushHubCaches(is_string($previousId) ? $previousId : null, $city->id);

        return $city;
    }

    /**
     * A lookup reduced to what the registry stores: the OSM triple in its
     * stored form (one letter for the type), the name, the country, the
     * centroid and the name's slug.
     *
     * @param  array<string, mixed>  $lookup
     * @return CanonicalIdentity
     *
     * @throws InvalidArgumentException when the lookup carries no identifiable, locatable object
     */
    private static function identityOf(array $lookup): array
    {
        $osmType = $lookup['osm_type'] ?? null;
        $osmId = $lookup['osm_id'] ?? null;
        $osmClass = $lookup['osm_class'] ?? null;
        $name = $lookup['name'] ?? null;
        $latitude = $lookup['latitude'] ?? null;
        $longitude = $lookup['longitude'] ?? null;
        $wikidataId = $lookup['wikidata_id'] ?? null;
        $countryCode = $lookup['country_code'] ?? null;
        $names = $lookup['names'] ?? null;

        if (! is_string($osmType) || $osmType === ''
            || ! (is_int($osmId) || (is_string($osmId) && ctype_digit($osmId)))
            || ! is_string($osmClass)
            || ! is_string($name)
            || ! is_numeric($latitude)
            || ! is_numeric($longitude)) {
            throw new InvalidArgumentException('A canonical lookup needs an OSM type, id and class, a name and coordinates.');
        }

        return [
            'osm_type' => Str::upper(Str::substr($osmType, 0, 1)),
            'osm_id' => (int) $osmId,
            'osm_class' => $osmClass,
            'wikidata_id' => is_string($wikidataId) && $wikidataId !== '' && mb_strlen($wikidataId) <= 16 ? $wikidataId : null,
            'name' => $name,
            'names' => self::namesOf(is_array($names) ? $names : []),
            'country_code' => Country::upgradeToAlpha3(is_string($countryCode) ? $countryCode : null),
            'latitude' => (float) $latitude,
            'longitude' => (float) $longitude,
            'slug' => SlugService::generate($name),
        ];
    }

    /**
     * A lookup's names per language, kept to the supported locales and to
     * non-empty strings. A lookup from a cache written before names were
     * part of the shape (D390) has none: an empty list changes nothing.
     *
     * @param  array<mixed>  $names
     * @return array<string, string>
     */
    private static function namesOf(array $names): array
    {
        $supported = [];
        $locales = config('app.available_locales');

        foreach (is_array($locales) ? $locales : [] as $locale) {
            if (is_string($locale) && $locale !== '') {
                $supported[] = $locale;
            }
        }

        return array_intersect_key(LocalizedName::clean($names), array_flip($supported));
    }

    /**
     * The registry row that already carries the lookup's OSM identity.
     *
     * @param  CanonicalIdentity  $city
     */
    private function findByTriple(array $city): ?City
    {
        return City::query()
            ->where('osm_type', $city['osm_type'])
            ->where('osm_id', $city['osm_id'])
            ->where('osm_class', $city['osm_class'])
            ->first();
    }

    /**
     * The legacy row a lookup may claim: it holds the slug of the lookup's
     * name, carries no identity yet, and is in the lookup's country. The
     * country check is what keeps a same-named city elsewhere from taking
     * the row: correcting a wrong country is the rebuild command's job, and
     * an interactive claim must not guess.
     *
     * @param  CanonicalIdentity  $city
     */
    private function claimableLegacyRow(array $city): ?City
    {
        if ($city['slug'] === '' || $city['country_code'] === null) {
            return null;
        }

        return City::query()
            ->where('slug', $city['slug'])
            ->whereNull('osm_id')
            ->where('country', $city['country_code'])
            ->first();
    }

    /**
     * The slug of a new row, through SlugService::unique(): the bare slug
     * of the name while no row holds it. Once a row holds it, that row is
     * another city — the lookup did not claim it, so it has another
     * identity or another country — and the slug becomes the bare slug
     * plus the OSM id: the same for the object every time.
     *
     * @param  CanonicalIdentity  $city
     */
    private function slugFor(array $city): string
    {
        $taken = $city['slug'] !== '' && City::query()->where('slug', $city['slug'])->exists();

        return SlugService::unique(City::query(), 'slug', $taken ? "{$city['slug']}-{$city['osm_id']}" : $city['name'], 'city');
    }

    /**
     * Give a row that carries no identity yet the lookup's identity,
     * country and centroid. Slug, name, curation and SEO are not touched:
     * a claimed hub keeps its URL and everything an admin curated on it.
     *
     * @param  CanonicalIdentity  $city
     */
    private function adoptIdentity(City $row, array $city): City
    {
        $row->forceFill(self::identityAttributes($city));

        $named = $this->setMissingNames($row, $city['names']);

        $row->save();

        if ($named) {
            $this->flushHubCaches(null, $row->id);
        }

        $this->learnCanonicalAliases($row, $city);

        return $row;
    }

    /**
     * The columns a lookup fixes on a row: the identity, the country, the
     * centroid, and the geohash_4 and region_prefix derived from it.
     *
     * @param  CanonicalIdentity  $city
     * @return array{osm_type: string, osm_id: int, osm_class: string, wikidata_id: string|null, country: string|null, latitude: float, longitude: float, geohash_4: string, region_prefix: string}
     */
    private static function identityAttributes(array $city): array
    {
        $geohash = Geohash::tilePrefix($city['latitude'], $city['longitude'], self::CENTROID_GEOHASH_LENGTH);

        return [
            'osm_type' => $city['osm_type'],
            'osm_id' => $city['osm_id'],
            'osm_class' => $city['osm_class'],
            'wikidata_id' => $city['wikidata_id'],
            'country' => $city['country_code'],
            'latitude' => $city['latitude'],
            'longitude' => $city['longitude'],
            'geohash_4' => $geohash,
            'region_prefix' => substr($geohash, 0, self::CLUSTER_GEOHASH_PREFIX_LENGTH),
        ];
    }

    /**
     * @param  CanonicalIdentity  $city
     */
    private function createCanonical(string $slug, array $city): City
    {
        $row = City::create([
            ...self::identityAttributes($city),
            'slug' => $slug,
            'city' => $city['name'],
            // No entry at all when the lookup carried no names: a null written
            // here would be stored as a translation (Spatie), not as "no name".
            ...($city['names'] === [] ? [] : ['display_name' => $city['names']]),
            'curation_state' => 'discovered',
        ]);

        $this->learnCanonicalAliases($row, $city);

        return $row;
    }

    /**
     * Give an identified hub the names OpenStreetMap has for it in each
     * language (D390): the catch-up for rows that took their identity before
     * names came along (the localize-names command). A language the row
     * already names stays as it is — what an admin curated wins — and the
     * lookup must carry the row's own identity.
     *
     * @param  array<string, mixed>  $lookup  one element of what GeocodingService::lookupCities(), reverseCity() or searchCities() returns
     * @return array{named: bool, aliases: int} whether a name was written, and how many aliases were learned
     *
     * @throws InvalidArgumentException when the row was deleted or the lookup names another city
     */
    public function fillLocalizedName(City $row, array $lookup): array
    {
        $city = self::identityOf($lookup);

        // Database truth: the caller's instance can be stale.
        $fresh = $row->fresh() ?? throw new InvalidArgumentException('Only a saved city row can be given names.');
        $owner = $this->findByTriple($city);

        if (! $fresh->hasCanonicalIdentity() || $owner === null || $owner->getKey() !== $fresh->getKey()) {
            throw new InvalidArgumentException('The lookup names another city than this row.');
        }

        $named = $this->setMissingNames($fresh, $city['names']);

        if ($named) {
            $fresh->save();
            $this->flushHubCaches(null, $fresh->id);
        }

        return [
            'named' => $named,
            'aliases' => $this->learnCanonicalAliases($fresh, $city),
        ];
    }

    /**
     * Put on a row — without saving it — every name of a language it has
     * none for yet.
     *
     * @param  array<string, string>  $names
     */
    private function setMissingNames(City $row, array $names): bool
    {
        $missing = array_diff_key($names, $row->displayNames());

        foreach ($missing as $locale => $name) {
            $row->setTranslation('display_name', $locale, $name);
        }

        return $missing !== [];
    }

    /**
     * Teach the alias book what OpenStreetMap calls the city: its local
     * name and each name per language.
     *
     * @param  CanonicalIdentity  $city
     */
    private function learnCanonicalAliases(City $row, array $city): int
    {
        return $this->aliases->learn($row, [$city['name'], ...$city['names']], CityAliasService::SOURCE_CANONICAL);
    }

    /**
     * The columns a typed name is compared against: the registry name and
     * every supported locale's display name. A locale reaches an expression
     * only as a bare language code.
     *
     * @return list<string>
     */
    private static function nameColumns(): array
    {
        $columns = ['city'];
        $locales = config('app.available_locales');

        foreach (is_array($locales) ? $locales : [] as $locale) {
            if (is_string($locale) && preg_match('/^[a-z]{2}(_[A-Za-z]{2})?$/', $locale) === 1) {
                $columns[] = "(display_name->>'{$locale}')";
            }
        }

        return $columns;
    }

    /**
     * The best trigram similarity between the query and any name column —
     * one placeholder per column.
     */
    private static function nameSimilarity(): string
    {
        $parts = array_map(fn (string $column): string => "similarity({$column}, ?)", self::nameColumns());

        return 'greatest('.implode(', ', $parts).')';
    }

    /**
     * "Close enough" for the trigram indexes — one placeholder per column.
     */
    private static function nameRoughMatch(): string
    {
        $parts = array_map(fn (string $column): string => "{$column} % ?", self::nameColumns());

        return implode(' OR ', $parts);
    }

    /**
     * A cell that could not be resolved. The cell string is the only
     * location data in the line — never a coordinate or a city name (D360).
     */
    private function logResolveFailed(string $cell, string $reason, ?Throwable $exception = null): void
    {
        Log::warning('cityhub.resolve_failed', [
            'cell' => $cell,
            'reason' => $reason,
            'exception' => $exception === null ? null : $exception::class,
        ]);
    }

    /**
     * Flush the summary caches of both affected hubs — a location moving
     * between hubs invalidates the old and the new one — and the cities
     * sitemap, whose qualifying set the move can change.
     */
    private function flushHubCaches(?string $previousId, string $currentId): void
    {
        $slugs = City::query()
            ->whereKey(array_filter([$previousId, $currentId], fn (?string $id): bool => $id !== null))
            ->pluck('slug');

        foreach ($slugs as $slug) {
            if (is_string($slug)) {
                $this->cityDirectory->forget($slug);
            }
        }

        $this->seoCache->forgetSitemap('cities');
        $this->seoCache->forgetIndex();
    }
}
