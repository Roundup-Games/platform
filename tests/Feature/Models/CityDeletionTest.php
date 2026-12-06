<?php

use App\Exceptions\CityInUse;
use App\Models\City;
use App\Models\CityAlias;
use App\Models\CityCell;
use App\Models\Location;
use App\Models\User;
use App\Services\CityAliasService;
use App\Services\CityMergeService;

/*
 * Deleting a city hub. A hub is deleted only while no place points at it
 * (merged tombstones included): a hub that still has places is retired by
 * merging it into the hub they belong to (CityMergeService), and the
 * refusal says so. Learned aliases go with the hub. Members do not stand in
 * the way — a member is never deleted with a hub: their home_city_id is
 * cleared (ON DELETE SET NULL) and the other area columns stay on the row
 * (K023).
 *
 * Until 2026-12-06 a plain delete failed with a raw foreign-key violation on
 * the first place or learned alias, and a hub holding only tombstones looked
 * empty to every check the admin made.
 */

beforeEach(function () {
    serializeCityRegistryWrites();
});

function cityDeletionHub(string $slug): City
{
    return City::factory()->create(['slug' => $slug, 'city' => ucfirst($slug)]);
}

function cityDeletionAlias(City $city, string $key): CityAlias
{
    return CityAlias::query()->create([
        'normalized_key' => $key,
        'alias' => ucfirst($key),
        'city_id' => $city->getKey(),
        'source' => CityAliasService::SOURCE_MERGE,
    ]);
}

/** A random geohash-5 cell: the cell table is keyed by the cell alone. */
function cityDeletionCell(): string
{
    $alphabet = '0123456789bcdefghjkmnpqrstuvwxyz';
    $cell = '';

    for ($i = 0; $i < 5; $i++) {
        $cell .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }

    return $cell;
}

it('deletes an empty hub together with its learned aliases and cached cells', function () {
    $hub = cityDeletionHub('erlangen');
    cityDeletionAlias($hub, 'erlanga');
    CityCell::query()->create(['geohash' => cityDeletionCell(), 'city_id' => $hub->getKey()]);

    expect($hub->delete())->toBeTrue()
        ->and(City::query()->whereKey($hub->getKey())->exists())->toBeFalse()
        ->and(CityAlias::query()->where('city_id', $hub->getKey())->exists())->toBeFalse()
        ->and(CityCell::query()->where('city_id', $hub->getKey())->exists())->toBeFalse();
});

it('refuses to delete a hub that still has places, names what stands in the way, and changes nothing', function () {
    $hub = cityDeletionHub('erlangen');
    Location::factory()->inCity($hub)->count(2)->create();

    expect(fn () => $hub->delete())->toThrow(CityInUse::class, '2 places are linked to it')
        ->and(City::query()->whereKey($hub->getKey())->exists())->toBeTrue()
        ->and(Location::query()->where('city_id', $hub->getKey())->count())->toBe(2);
});

it('counts a merged place tombstone as a place, although the plain relation hides it', function () {
    $hub = cityDeletionHub('erlangen');
    $survivor = Location::factory()->create(['city' => 'Erlangen', 'country' => 'DEU', 'latitude' => 49.5897, 'longitude' => 11.0067]);
    Location::factory()->inCity($hub)->mergedInto($survivor)->create();

    // The hub looks empty to the relation every earlier check used.
    expect($hub->locations()->exists())->toBeFalse();

    expect(fn () => $hub->delete())->toThrow(CityInUse::class, '1 place is linked to it')
        ->and(City::query()->whereKey($hub->getKey())->exists())->toBeTrue();
});

it("deletes a hub that is members' home area, clears their home hub and leaves their other area columns in place", function () {
    $hub = cityDeletionHub('erlangen');
    $member = User::factory()->withHomeArea($hub, 'u33dc')->create();

    expect($member->home_city_id)->toBe($hub->getKey())
        ->and($member->hasHomeArea())->toBeTrue();

    expect($hub->delete())->toBeTrue();

    // K023: the member holds no home city while the residual columns stay —
    // which is why every reader has to require home_city_id.
    $member->refresh();

    expect($member->home_city_id)->toBeNull()
        ->and($member->hasHomeArea())->toBeFalse()
        ->and($member->home_geohash_5)->toBe('u33dc');
});

it('refuses for the places only when a hub has places and members', function () {
    $hub = cityDeletionHub('erlangen');
    Location::factory()->inCity($hub)->create();
    User::factory()->withHomeArea($hub)->count(3)->create();

    expect(fn () => $hub->delete())->toThrow(CityInUse::class, '1 place is linked to it')
        ->and(fn () => $hub->delete())->not->toThrow(CityInUse::class, 'member')
        ->and(User::query()->where('home_city_id', $hub->getKey())->count())->toBe(3);
});

it('still retires the source of a merge, which empties it first, and keeps the aliases the merge handed over', function () {
    $source = cityDeletionHub('erlangen');
    $target = cityDeletionHub('bamberg');
    Location::factory()->inCity($source)->create();
    User::factory()->withHomeArea($source)->create();
    cityDeletionAlias($source, 'erlanga');

    app(CityMergeService::class)->merge($source->fresh(), $target->fresh());

    expect(City::query()->whereKey($source->getKey())->exists())->toBeFalse()
        ->and(CityAlias::query()->where('city_id', $target->getKey())->where('normalized_key', 'erlanga')->exists())->toBeTrue()
        ->and(CityAlias::query()->where('city_id', $target->getKey())->where('normalized_key', 'erlangen')->exists())->toBeTrue()
        ->and(Location::query()->where('city_id', $target->getKey())->count())->toBe(1)
        ->and(User::query()->where('home_city_id', $target->getKey())->count())->toBe(1);
});
