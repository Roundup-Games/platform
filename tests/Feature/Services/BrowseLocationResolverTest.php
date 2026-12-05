<?php

use App\Models\City;
use App\Services\BrowseLocationResolver;
use App\Services\GeocodingService;
use App\Services\Geohash;

/*
 * BrowseLocationResolver: typed text → a coarse browse location, the registry
 * first and the geocoder only when the registry has nothing (D360(5), D359).
 * Whatever the source, the answer is a geohash-5 cell — the unit a device fix
 * is reduced to — plus a label and the point the cell was cut from.
 *
 * Geohashes are pinned literals (Geohash::tilePrefix at authoring time):
 *   Berlin 52.52/13.405 → u33dc
 *   Munich 48.1372/11.5756 → u281z
 */

/** A registry city, as the area screen and the rebuild create them. */
function browse_registryCity(array $overrides = []): City
{
    return City::factory()->canonical(array_merge([
        'city' => 'Berlin',
        'slug' => 'berlin',
        'country' => 'DEU',
        'latitude' => 52.52,
        'longitude' => 13.405,
    ], $overrides))->create();
}

/** A city-level object as GeocodingService::searchCities() returns it. */
function browse_cityLookup(array $overrides = []): array
{
    return array_merge([
        'osm_type' => 'R',
        'osm_id' => 62422,
        'osm_class' => 'boundary',
        'wikidata_id' => 'Q64',
        'name' => 'Berlin',
        'country_code' => 'DEU',
        'latitude' => 52.52,
        'longitude' => 13.405,
    ], $overrides);
}

describe('BrowseLocationResolver', function () {
    it('answers a registry city by its curated name and centroid, and never asks the geocoder', function () {
        browse_registryCity();
        $geocoder = Mockery::mock(GeocodingService::class);
        $geocoder->shouldReceive('searchCities')->never();
        app()->instance(GeocodingService::class, $geocoder);

        $resolved = app(BrowseLocationResolver::class)->resolve('Berlin');

        expect($resolved)->toEqual(['cell' => 'u33dc', 'lat' => 52.52, 'lng' => 13.405, 'label' => 'Berlin (DEU)']);
    });

    it('names a registry city in the language of the reader, for a typed translation too', function () {
        // The production shape: a row keyed on "Munich", with what OpenStreetMap
        // calls it in each language (D390).
        browse_registryCity([
            'city' => 'Munich',
            'slug' => 'munich',
            'latitude' => 48.1372,
            'longitude' => 11.5756,
            'display_name' => ['en' => 'Munich', 'de' => 'München'],
        ]);
        $geocoder = Mockery::mock(GeocodingService::class);
        $geocoder->shouldReceive('searchCities')->never();
        app()->instance(GeocodingService::class, $geocoder);

        app()->setLocale('de');
        $german = app(BrowseLocationResolver::class)->resolve('München');

        app()->setLocale('en');
        $english = app(BrowseLocationResolver::class)->resolve('München');

        // The typed translation resolves in the registry, to the same cell, under each language's name.
        expect($german)->toEqual(['cell' => 'u281z', 'lat' => 48.1372, 'lng' => 11.5756, 'label' => 'München (DEU)'])
            ->and($english['label'])->toBe('Munich (DEU)')
            ->and($english['cell'])->toBe('u281z');
    });

    it('finds a registry city by a normalised name, as the area screen does', function () {
        browse_registryCity(['city' => 'München', 'slug' => 'munchen', 'latitude' => 48.1372, 'longitude' => 11.5756]);

        $resolved = app(BrowseLocationResolver::class)->resolve('Muenchen');

        expect($resolved['cell'])->toBe('u281z')
            ->and($resolved['label'])->toBe('München (DEU)');
    });

    it('falls back to a city-level geocoder result when the registry does not know the text', function () {
        $geocoder = Mockery::mock(GeocodingService::class);
        $geocoder->shouldReceive('searchCities')->once()->with('Berlin')->andReturn([browse_cityLookup()]);
        app()->instance(GeocodingService::class, $geocoder);

        $resolved = app(BrowseLocationResolver::class)->resolve('Berlin');

        expect($resolved)->toEqual(['cell' => 'u33dc', 'lat' => 52.52, 'lng' => 13.405, 'label' => 'Berlin (DEU)']);
    });

    it('writes no registry row on the geocoder leg: browsing never provisions a hub', function () {
        $geocoder = Mockery::mock(GeocodingService::class);
        $geocoder->shouldReceive('searchCities')->once()->andReturn([browse_cityLookup()]);
        app()->instance(GeocodingService::class, $geocoder);

        app(BrowseLocationResolver::class)->resolve('Berlin');

        expect(City::count())->toBe(0);
    });

    it('prefers the registry row a geocoder result already stands for: curated name and centroid win', function () {
        // The registry knows the OBJECT (by its OSM triple) but not the typed text.
        browse_registryCity(['city' => 'Berlin-Kreuzberg', 'latitude' => 52.5, 'longitude' => 13.4, 'osm_type' => 'R', 'osm_id' => 62422, 'osm_class' => 'boundary']);
        $geocoder = Mockery::mock(GeocodingService::class);
        $geocoder->shouldReceive('searchCities')->once()->andReturn([browse_cityLookup(['name' => 'Berlin'])]);
        app()->instance(GeocodingService::class, $geocoder);

        $resolved = app(BrowseLocationResolver::class)->resolve('Brrlin');

        expect($resolved['label'])->toBe('Berlin-Kreuzberg (DEU)')
            ->and($resolved['lat'])->toBe(52.5)
            ->and($resolved['lng'])->toBe(13.4);
    });

    it('uses the geocoder point when the registry row for the object carries no centroid yet', function () {
        // A legacy row the rebuild has not adopted: no centroid is no answer,
        // so the geocoder's own point and name stand.
        browse_registryCity(['latitude' => null, 'longitude' => null, 'osm_type' => 'R', 'osm_id' => 62422, 'osm_class' => 'boundary']);
        $geocoder = Mockery::mock(GeocodingService::class);
        $geocoder->shouldReceive('searchCities')->once()->andReturn([browse_cityLookup()]);
        app()->instance(GeocodingService::class, $geocoder);

        $resolved = app(BrowseLocationResolver::class)->resolve('Brrlin');

        expect($resolved)->toEqual(['cell' => 'u33dc', 'lat' => 52.52, 'lng' => 13.405, 'label' => 'Berlin (DEU)']);
    });

    it('answers nothing when neither the registry nor the geocoder knows the text', function () {
        $geocoder = Mockery::mock(GeocodingService::class);
        $geocoder->shouldReceive('searchCities')->once()->andReturn([]);
        app()->instance(GeocodingService::class, $geocoder);

        expect(app(BrowseLocationResolver::class)->resolve('Nowhereville'))->toBeNull();
    });

    it('answers nothing for blank text, before any lookup', function () {
        $geocoder = Mockery::mock(GeocodingService::class);
        $geocoder->shouldReceive('searchCities')->never();
        app()->instance(GeocodingService::class, $geocoder);

        expect(app(BrowseLocationResolver::class)->resolve('   '))->toBeNull();
    });

    it('reduces the geocoder leg to a cell too, so both legs reach the server in one shape', function () {
        $geocoder = Mockery::mock(GeocodingService::class);
        $geocoder->shouldReceive('searchCities')->once()->andReturn([browse_cityLookup(['latitude' => 48.1372, 'longitude' => 11.5756, 'name' => 'München', 'country_code' => null])]);
        app()->instance(GeocodingService::class, $geocoder);

        $resolved = app(BrowseLocationResolver::class)->resolve('Muenchen');

        expect($resolved['cell'])->toBe('u281z')
            ->and($resolved['label'])->toBe('München');
    });
});
