<?php

use App\Exceptions\CityInUse;
use App\Filament\Resources\CityResource;
use App\Filament\Resources\CityResource\Pages\EditCity;
use App\Filament\Resources\CityResource\Pages\ListCities;
use App\Models\City;
use App\Models\CityAlias;
use App\Models\Location;
use App\Models\User;
use App\Services\CityDirectoryService;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\PermissionRegistrar;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\get;

//
// CityResource (D171): the admin surface over the city hub REGISTRY.
//
// The contract flipped from "create rows with derived slugs" to "curate
// auto-provisioned rows": there is no create page, identity fields are
// read-only, and curation (intro/featured/hidden) promotes a discovered
// row to curated via the City::saving hook. Every City write still
// flushes the affected summary cache via CityHubCacheObserver.
//
// geohash_4 is recomputed from lat/lng on save, so locations are seeded
// via coordinates and geohash_4 is never set directly (PG trigger, known
// gotcha). Fixed DACH coordinates pin cluster regions (CityHubPageTest
// convention):
//   Berlin  52.5200/13.4050 -> u33 region
//   Hamburg 53.5511/9.9937  -> u1x region
//
// Helpers carry a cityResource prefix — same-named globals in one Pest
// process fatal ("cannot redeclare function").
//
// A hub is a registry row (D359): the test creates it with createHubCity()
// and attaches its locations with inCity(). Saving a Location links nothing
// and writes no registry row (D366), so curation (City::updateOrCreate)
// edits the row the fixture made.
function cityResourceLocation(City $city, float $lat, float $lng, array $overrides = []): Location
{
    return Location::factory()->inCity($city)->create(array_merge([
        'latitude' => $lat,
        'longitude' => $lng,
    ], $overrides));
}

/** Curate the registry row for a cluster (mirrors the product flow). */
function cityResourceCurate(string $slug, array $attributes): City
{
    return City::updateOrCreate(['slug' => $slug], $attributes);
}

/**
 * Berlin as the registry leaves it once resolved (D359): one OSM relation
 * with a Wikidata id and a pinned centroid.
 */
function cityResourceResolvedBerlin(): City
{
    return createHubCity('Berlin', 52.5200, 13.4050, [
        'osm_type' => 'R',
        'osm_id' => 62422,
        'osm_class' => 'boundary',
        'wikidata_id' => 'Q64',
    ]);
}

// Hub-fixture serialization: see serializeCityRegistryWrites() in tests/Pest.php.
beforeEach(function () {
    serializeCityRegistryWrites();
    seedRoles();

    setPermissionsTeamId(null);
    app()[PermissionRegistrar::class]->forgetCachedPermissions();

    $this->platformAdmin = User::factory()->create();
    $this->platformAdmin->assignRole('Platform Admin');
    $this->platformAdmin->unsetRelations();

    $this->regularUser = User::factory()->create();

    Filament::setCurrentPanel('admin');

    // City resolutions (positive AND negative) are cached; flush per test
    // so the observer-flush assertions observe only their own writes.
    Cache::flush();
});

// ── Access ────────────────────────────────────────────

describe('CityResource — access', function () {
    test('renders the List and Edit pages as Platform Admin', function () {
        $city = City::factory()->create(['slug' => 'berlin', 'city' => 'Berlin']);

        actingAs($this->platformAdmin);

        get('/admin/cities')->assertSuccessful();
        get("/admin/cities/{$city->getKey()}/edit")->assertSuccessful();
    });

    test('has no create route — registry rows are auto-provisioned, never hand-created', function () {
        actingAs($this->platformAdmin);

        get('/admin/cities/create')->assertNotFound();
    });

    test('denies regular users access to the admin surface', function () {
        actingAs($this->regularUser);

        get('/admin/cities')->assertForbidden();
    });
});

// ── Registry surfacing ────────────────────────────────

describe('CityResource — registry surfacing', function () {
    test('lists auto-provisioned hubs with the triage badge counting discovered rows', function () {
        expect(CityResource::getNavigationBadge())->toBeNull(); // empty registry: no badge

        cityResourceLocation(createHubCity('Berlin', 52.5200, 13.4050), 52.5200, 13.4050);
        cityResourceLocation(createHubCity('Hamburg', 53.5511, 9.9937), 53.5511, 9.9937);

        // Both registry rows are discovered — triage queue is 2.
        expect(City::query()->where('curation_state', 'discovered')->count())->toBe(2)
            ->and(CityResource::getNavigationBadge())->toBe('2');

        // Curation drains the queue.
        cityResourceCurate('berlin', ['city' => 'Berlin', 'featured' => true]);
        expect(CityResource::getNavigationBadge())->toBe('1');
    });
});

// ── Curation form ─────────────────────────────────────

describe('CityResource — curation', function () {
    test('saves the intro per locale across an active-locale switch', function () {
        $city = City::factory()->create(['slug' => 'berlin', 'city' => 'Berlin']);

        actingAs($this->platformAdmin);

        Livewire\Livewire::test(EditCity::class, ['record' => $city->getKey()])
            ->fillForm(['intro' => 'Board game nights in Berlin.'])
            ->set('activeLocale', 'de')
            ->fillForm(['intro' => 'Brettspielabende in Berlin.'])
            ->call('save')
            ->assertHasNoErrors();

        $city->refresh();

        expect($city->getTranslation('intro', 'en'))->toBe('Board game nights in Berlin.')
            ->and($city->getTranslation('intro', 'de'))->toBe('Brettspielabende in Berlin.');
    });

    test('saves SEO overrides per locale across an active-locale switch', function () {
        cityResourceLocation(createHubCity('Berlin', 52.5200, 13.4050), 52.5200, 13.4050);
        $city = City::query()->where('slug', 'berlin')->firstOrFail();

        actingAs($this->platformAdmin);

        Livewire\Livewire::test(EditCity::class, ['record' => $city->getKey()])
            ->fillForm(['seo_title' => 'Berlin SEO EN'])
            ->fillForm(['seo_description' => 'Berlin meta EN.'])
            ->set('activeLocale', 'de')
            ->fillForm(['seo_title' => 'Berlin SEO DE'])
            ->call('save')
            ->assertHasNoErrors();

        $city->refresh();

        expect($city->getTranslation('seo_title', 'en'))->toBe('Berlin SEO EN')
            ->and($city->getTranslation('seo_title', 'de'))->toBe('Berlin SEO DE')
            ->and($city->getTranslation('seo_description', 'en'))->toBe('Berlin meta EN.')
            ->and($city->curation_state)->toBe('curated');
    });

    test('saves the display name per locale across an active-locale switch', function () {
        cityResourceLocation(createHubCity('Munich', 48.1351, 11.5820, ['slug' => 'munich']), 48.1351, 11.5820);
        $city = City::query()->where('slug', 'munich')->firstOrFail();

        actingAs($this->platformAdmin);

        Livewire\Livewire::test(EditCity::class, ['record' => $city->getKey()])
            ->assertFormFieldExists('display_name')
            ->fillForm(['display_name' => 'Munich'])
            ->set('activeLocale', 'de')
            ->fillForm(['display_name' => 'München'])
            ->call('save')
            ->assertHasNoErrors();

        expect($city->fresh()->displayNames())->toEqual(['en' => 'Munich', 'de' => 'München'])
            ->and($city->fresh()->displayName('de'))->toBe('München');
    });

    test('promotes a discovered row to curated on first curation and never demotes', function () {
        cityResourceLocation(createHubCity('Berlin', 52.5200, 13.4050), 52.5200, 13.4050);

        $city = City::query()->where('slug', 'berlin')->firstOrFail();
        expect($city->curation_state)->toBe('discovered');

        actingAs($this->platformAdmin);

        Livewire\Livewire::test(EditCity::class, ['record' => $city->getKey()])
            ->fillForm(['featured' => true])
            ->call('save')
            ->assertHasNoErrors();

        assertDatabaseHas('cities', ['id' => $city->id, 'curation_state' => 'curated', 'featured' => true]);

        // Reverting the flag does not demote — the row stays curated.
        Livewire\Livewire::test(EditCity::class, ['record' => $city->getKey()])
            ->fillForm(['featured' => false])
            ->call('save')
            ->assertHasNoErrors();

        assertDatabaseHas('cities', ['id' => $city->id, 'curation_state' => 'curated', 'featured' => false]);
    });

    test('refuses to delete a hub that still has linked locations with a reason, not a database error', function () {
        cityResourceLocation(createHubCity('Berlin', 52.5200, 13.4050), 52.5200, 13.4050);

        $city = City::query()->where('slug', 'berlin')->firstOrFail();

        expect($city->locations()->exists())->toBeTrue()
            ->and(fn () => $city->delete())->toThrow(CityInUse::class, '1 place is linked to it')
            ->and(City::query()->whereKey($city->getKey())->exists())->toBeTrue();
    });
});

// ── Deletion ─────────────────────────────────────────
//
// The Delete actions stay visible for every hub and refuse one that still
// has places with the reason and the way out; hiding the button left an
// admin to guess and missed merged tombstones. A hub that is members' home
// area is deleted as designed (K023) — the confirmation says what that
// means. Bulk delete is all-or-nothing for the same reasons.

describe('CityResource — deletion', function () {
    test('deletes an empty hub with its learned aliases from the list', function () {
        $city = cityResourceResolvedBerlin();
        CityAlias::query()->create(['normalized_key' => 'berlyn', 'alias' => 'Berlyn', 'city_id' => $city->getKey()]);
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(ListCities::class)
            ->callTableAction('delete', $city)
            ->assertHasNoTableActionErrors();

        expect(City::query()->whereKey($city->getKey())->exists())->toBeFalse()
            ->and(CityAlias::query()->where('city_id', $city->getKey())->exists())->toBeFalse();
    });

    test('refuses from the list to delete a hub that has places, and says why', function () {
        $city = createHubCity('Hamburg', 53.5511, 9.9937);
        $survivor = Location::factory()->create(['city' => 'Hamburg', 'country' => 'DEU', 'latitude' => 53.5511, 'longitude' => 9.9937]);
        Location::factory()->inCity($city)->mergedInto($survivor)->create();
        actingAs($this->platformAdmin);

        // A merged tombstone: the hub looked empty to the relation the old
        // visibility check used, and the delete then failed on its key.
        expect($city->locations()->doesntExist())->toBeTrue();

        Livewire\Livewire::test(ListCities::class)
            ->callTableAction('delete', $city)
            ->assertNotified(cityDeletionRefusedNotification(1));

        expect(City::query()->whereKey($city->getKey())->exists())->toBeTrue();
    });

    test('deletes a hub that is members\' home area, after warning in the confirmation what that means', function () {
        // A member is never deleted with a hub: they lose it as their home
        // area (K023). The confirmation says so beforehand. A mounted
        // Filament modal is rendered in the browser, not in the test's HTML,
        // so the warning is asserted on the hub it is built for.
        $city = createHubCity('Hamburg', 53.5511, 9.9937);
        expect(CityResource::deletionWarning($city))->toBeNull();

        $members = User::factory()->withHomeArea($city)->count(2)->create();
        actingAs($this->platformAdmin);

        expect(CityResource::deletionWarning($city))
            ->toBe('This hub is the home area of 2 members. Deleting it clears their home area; they can set a new one.')
            ->and(CityResource::deletionWarning(cityResourceResolvedBerlin()))->toBeNull();

        Livewire\Livewire::test(ListCities::class)
            ->callTableAction('delete', $city)
            ->assertHasNoTableActionErrors();

        expect(City::query()->whereKey($city->getKey())->exists())->toBeFalse()
            ->and(User::query()->whereIn('id', $members->pluck('id'))->whereNull('home_city_id')->count())->toBe(2);
    });

    test('warns in the singular for a single member', function () {
        $city = createHubCity('Hamburg', 53.5511, 9.9937);
        User::factory()->withHomeArea($city)->create();

        expect(CityResource::deletionWarning($city))->toBe('This hub is the home area of 1 member. Deleting it clears their home area; they can set a new one.');
    });

    test('refuses from the edit page to delete a hub that has places, and says why', function () {
        $city = createHubCity('Hamburg', 53.5511, 9.9937);
        Location::factory()->inCity($city)->count(2)->create();
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(EditCity::class, ['record' => $city->getKey()])
            ->callAction('delete')
            ->assertActionHalted('delete')
            ->assertNotified(cityDeletionRefusedNotification(2));

        expect(City::query()->whereKey($city->getKey())->exists())->toBeTrue();
    });

    test('bulk delete removes empty hubs, aliases included', function () {
        $berlin = cityResourceResolvedBerlin();
        $hamburg = createHubCity('Hamburg', 53.5511, 9.9937);
        CityAlias::query()->create(['normalized_key' => 'berlyn', 'alias' => 'Berlyn', 'city_id' => $berlin->getKey()]);
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(ListCities::class)
            ->callTableBulkAction('delete', [$berlin->getKey(), $hamburg->getKey()])
            ->assertHasNoTableBulkActionErrors();

        expect(City::query()->whereIn('id', [$berlin->getKey(), $hamburg->getKey()])->count())->toBe(0)
            ->and(CityAlias::query()->where('city_id', $berlin->getKey())->exists())->toBeFalse();
    });

    test('bulk delete deletes nothing while one selected hub still has places, and names it', function () {
        $berlin = cityResourceResolvedBerlin();
        $hamburg = createHubCity('Hamburg', 53.5511, 9.9937);
        Location::factory()->inCity($hamburg)->create();
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(ListCities::class)
            ->callTableBulkAction('delete', [$berlin->getKey(), $hamburg->getKey()])
            ->assertTableBulkActionHalted('delete')
            ->assertNotified(
                Notification::make()
                    ->danger()
                    ->title('No hub was deleted')
                    ->body('Hamburg — 1 place is linked to it. A hub that still has places linked to it is retired by merging it into the hub they belong to.'),
            );

        expect(City::query()->whereIn('id', [$berlin->getKey(), $hamburg->getKey()])->count())->toBe(2);
    });

    test('bulk delete includes a hub that is members\' home area', function () {
        $berlin = cityResourceResolvedBerlin();
        $hamburg = createHubCity('Hamburg', 53.5511, 9.9937);
        $member = User::factory()->withHomeArea($hamburg)->create();
        actingAs($this->platformAdmin);

        Livewire\Livewire::test(ListCities::class)
            ->callTableBulkAction('delete', [$berlin->getKey(), $hamburg->getKey()])
            ->assertHasNoTableBulkActionErrors();

        expect(City::query()->whereIn('id', [$berlin->getKey(), $hamburg->getKey()])->count())->toBe(0)
            ->and($member->fresh()->home_city_id)->toBeNull();
    });
});

/** The notice an admin gets when a hub that still has places is not deleted. */
function cityDeletionRefusedNotification(int $places): Notification
{
    return Notification::make()
        ->danger()
        ->title('Hub not deleted')
        ->body(CityInUse::cannotDelete($places)->getMessage());
}

// ── Cache invalidation ────────────────────────────────

describe('CityResource — cache invalidation', function () {
    test('a City save flushes a previously-warmed summary cache', function () {
        cityResourceLocation(createHubCity('Berlin', 52.5200, 13.4050), 52.5200, 13.4050);

        app(CityDirectoryService::class)->resolveCity('berlin'); // warm (positive or negative — both cache)
        expect(Cache::has('city-hubs:summary:berlin'))->toBeTrue();

        cityResourceCurate('berlin', ['city' => 'Berlin', 'hidden' => true]);

        expect(Cache::missing('city-hubs:summary:berlin'))->toBeTrue();
    });

    test('a City save also flushes the cities sitemap and sitemap index', function () {
        cityResourceLocation(createHubCity('Berlin', 52.5200, 13.4050), 52.5200, 13.4050);
        Cache::set('seo:sitemap:cities', '<test>xml</test>');
        Cache::set('seo:sitemap:index', '<sitemapindex>test</sitemapindex>');

        cityResourceCurate('berlin', ['city' => 'Berlin', 'featured' => true]);

        expect(Cache::get('seo:sitemap:cities'))->toBeNull()
            ->and(Cache::get('seo:sitemap:index'))->toBeNull();
    });
});

// ── Canonical identity ───────────────────────────────

// A hub is one canonical OSM city (D359). The edit form shows that identity
// read-only: entries never reach the form data, so curation cannot write it.
describe('CityResource — canonical identity', function () {
    test('edit page shows the canonical identity of a resolved hub', function () {
        $city = cityResourceResolvedBerlin();

        actingAs($this->platformAdmin);

        Livewire\Livewire::test(EditCity::class, ['record' => $city->getKey()])
            ->assertSee('OSM type')
            ->assertSee('relation')
            ->assertSee('OSM id')
            ->assertSee('62422')
            ->assertSee('boundary')
            ->assertSee('Q64')
            ->assertSee('52.5200000, 13.4050000');
    });

    test('edit page says a legacy row is not resolved yet', function () {
        $city = City::factory()->create(['slug' => 'berlin', 'city' => 'Berlin']);

        actingAs($this->platformAdmin);

        Livewire\Livewire::test(EditCity::class, ['record' => $city->getKey()])
            ->assertSee('Not resolved to an OpenStreetMap city yet')
            ->assertDontSee('relation');
    });

    test('saving curation leaves the canonical identity untouched', function () {
        $city = cityResourceResolvedBerlin();

        actingAs($this->platformAdmin);

        Livewire\Livewire::test(EditCity::class, ['record' => $city->getKey()])
            ->fillForm(['featured' => true, 'intro' => 'Board game nights in Berlin.'])
            ->call('save')
            ->assertHasNoErrors();

        assertDatabaseHas('cities', [
            'id' => $city->id,
            'osm_type' => 'R',
            'osm_id' => 62422,
            'osm_class' => 'boundary',
            'wikidata_id' => 'Q64',
            'latitude' => '52.5200000',
            'longitude' => '13.4050000',
            'featured' => true,
            'curation_state' => 'curated',
        ]);
    });
});

// ── Member count snapshot ─────────────────────────────

// The cities table shows the member count the scheduled recompute
// snapshots (S03-T05): the stored column as it is — a real number where
// the recompute has written one, and no number where it has not.
describe('CityResource — member count', function () {
    test('lists the snapshot member count of each hub', function () {
        $berlin = createHubCity('Berlin', 52.5200, 13.4050);
        $hamburg = createHubCity('Hamburg', 53.5511, 9.9937);
        City::query()->whereKey($berlin->getKey())->update(['members_count' => 4]);

        actingAs($this->platformAdmin);

        Livewire\Livewire::test(ListCities::class)
            ->assertCanRenderTableColumn('members_count')
            ->assertTableColumnStateSet('members_count', 4, $berlin)
            // Not yet recomputed: no count — never a floored zero.
            ->assertTableColumnStateSet('members_count', null, $hamburg);
    });
});
