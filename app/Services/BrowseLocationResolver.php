<?php

namespace App\Services;

use App\Models\City;
use InvalidArgumentException;

/**
 * Where a visitor stands while browsing: the one resolution of typed text
 * into a coarse browse location (D360(5), D359).
 *
 * The registry answers first — a city the platform already knows, by its
 * normalised name or a close match — and the geocoder only when the
 * registry has nothing. The geocoder leg asks for city-level objects only
 * (GeocodingService::searchCities()), never "the first thing Nominatim
 * returns for this text", and writes no registry row: a guest who types a
 * city the platform has never seen browses from that city's centroid, and
 * the registry learns about the city when a host or a member brings it in.
 *
 * Whatever the source, the answer is reduced to a geohash-5 cell: the same
 * coarse unit a device fix is reduced to, so a typed city and a browser fix
 * reach the server in one shape and nothing finer than a cell is persisted
 * client-side.
 *
 * @phpstan-type CityLookup array{osm_type: string, osm_id: int, osm_class: string, wikidata_id: string|null, name: string, country_code: string|null, latitude: float, longitude: float}
 * @phpstan-type BrowseLocation array{cell: string, lat: float, lng: float, label: string}
 */
class BrowseLocationResolver
{
    public function __construct(
        private readonly CityRegistryService $registry,
        private readonly GeocodingService $geocoding,
    ) {}

    /**
     * @param  string  $query  the city a visitor typed
     * @return BrowseLocation|null null when neither the registry nor the geocoder knows the text
     */
    public function resolve(string $query): ?array
    {
        $query = trim($query);

        if ($query === '') {
            return null;
        }

        $city = $this->registry->searchByName($query, 1)->first();

        // A registry row the rebuild has not adopted yet carries no centroid
        // and is no answer: the geocoder leg runs for it like for a miss.
        if ($city instanceof City && $city->latitude !== null && $city->longitude !== null) {
            return $this->fromCity($city);
        }

        // The registry has nothing to stand on: one city-level geocoder
        // search, cached and slot-limited inside GeocodingService.
        /** @var CityLookup|null $found */
        $found = $this->geocoding->searchCities($query)[0] ?? null;

        if ($found === null) {
            return null;
        }

        // A registry row for that object, when one exists: its curated name
        // and centroid win over the geocoder's. Read-only — browsing never
        // provisions a hub (D366).
        $known = $this->registry->findCanonical($found);

        if ($known instanceof City && $known->latitude !== null && $known->longitude !== null) {
            return $this->fromCity($known);
        }

        return $this->fromPoint($found['latitude'], $found['longitude'], $this->labelFor($found['name'], $found['country_code']));
    }

    /**
     * A registry city that carries a centroid: the centroid and its name in
     * the reader's language (the registry name when it has none). Callers
     * check the centroid first.
     *
     * @return BrowseLocation
     */
    private function fromCity(City $city): array
    {
        return $this->fromPoint((float) $city->latitude, (float) $city->longitude, $this->labelFor($city->displayName(), $city->country));
    }

    /**
     * @return BrowseLocation
     *
     * @throws InvalidArgumentException when the name is empty
     */
    private function fromPoint(float $lat, float $lng, string $label): array
    {
        if ($label === '') {
            throw new InvalidArgumentException('A browse location needs a label.');
        }

        return [
            'cell' => Geohash::tilePrefix($lat, $lng, 5),
            'lat' => $lat,
            'lng' => $lng,
            'label' => $label,
        ];
    }

    /**
     * "Berlin", or "München (DEU)" when the platform also knows the country.
     * Country codes stay in the app's ISO alpha-3 form (D173).
     */
    private function labelFor(string $name, ?string $countryCode): string
    {
        $name = trim($name);

        if ($name === '') {
            return '';
        }

        return $countryCode !== null && $countryCode !== ''
            ? "{$name} ({$countryCode})"
            : $name;
    }
}
