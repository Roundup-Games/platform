<?php

namespace App\Models;

use App\Exceptions\CityInUse;
use App\Models\Concerns\HasPlatformUuid;
use App\Support\LocalizedName;
use Database\Factories\CityFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Spatie\Translatable\HasTranslations;

/**
 * City hub registry row (D171, D359) — one canonical city: the
 * OpenStreetMap administrative object a reverse lookup resolves to,
 * identified by its OSM triple (osm_type N/W/R, osm_id, osm_class) with its
 * Wikidata id and centroid. Linked from locations.city_id, which only
 * CityRegistryService::linkToCity() and CityMergeService::merge() write.
 * Typed text is merely the search query that leads to one of these objects
 * and never defines identity; saving a Location never writes here (D366).
 *
 * A row created before D359 is a legacy row — a cluster of typed text plus
 * a geohash region — and carries no identity until CityRegistryService
 * claims it; hasCanonicalIdentity() tells the two apart.
 *
 * Curation is triage on top of identity: curation_state promotes
 * discovered -> curated on first admin touch (intro/seo/featured/hidden —
 * the City::saving hook), never demotes. featured force-qualifies a hub
 * over both thresholds and feeds the featured rail; hidden removes it
 * from every public surface (enforced inside CityDirectoryService's
 * resolution); intro is translatable hero copy. region_prefix records the
 * first three characters of the centroid's geohash cell (geohash_4). The
 * snapshot columns are kept fresh by the scheduled cityhubs:recompute
 * command; members_count among them is how many members are based in the
 * city at the last recompute — the admin's view, and the second key of the
 * area screen's ranked hub list (HomeAreaHint), where a rank may lag a
 * member's move by one recompute — while the hub page reads the count live
 * from CityDirectoryService's cached resolution.
 *
 * Slugs are a frozen public URL contract (/cities/{slug}). A new city
 * takes the bare slug of its name when that is free; when another city
 * holds it, the slug gets the OSM id as its suffix.
 *
 * `city` is the registry name — one string, what the search tiers and the
 * rebuild group by. `display_name` is what readers are shown per language
 * (D390): OpenStreetMap's `name:<locale>`, written by CityRegistryService
 * when a row takes its identity and editable per locale in the back
 * office; a locale without an entry falls back to `city` (displayName()).
 * The saving hook does not treat it as curation: the registry fills it
 * without an admin.
 *
 * @property string $id
 * @property string $slug
 * @property string $city
 * @property array<string, string|null>|null $display_name
 * @property string|null $country
 * @property string|null $region_prefix
 * @property string|null $osm_type
 * @property int|null $osm_id
 * @property string|null $osm_class
 * @property string|null $wikidata_id
 * @property string|null $latitude
 * @property string|null $longitude
 * @property string|null $geohash_4
 * @property string|null $intro
 * @property string|null $seo_title
 * @property string|null $seo_description
 * @property bool $featured
 * @property bool $hidden
 * @property string $curation_state
 * @property int|null $upcoming_activity_count
 * @property int|null $verified_venues_count
 * @property int|null $members_count
 * @property Carbon|null $recomputed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class City extends Model
{
    /** @use HasFactory<CityFactory> */
    use HasFactory;

    use HasPlatformUuid;
    use HasTranslations;

    /** @var array<int, string> */
    public array $translatable = ['intro', 'seo_title', 'seo_description', 'display_name'];

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'featured' => 'boolean',
            'hidden' => 'boolean',
            'upcoming_activity_count' => 'integer',
            'verified_venues_count' => 'integer',
            'members_count' => 'integer',
            'recomputed_at' => 'datetime',
            'osm_id' => 'integer',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
        ];
    }

    protected static function booted(): void
    {
        // Curation state promotion (D171): a discovered row becomes
        // curated the first time an admin touches a curation field. Never
        // demotes — reverting an edit leaves the row curated, which is the
        // honest audit state (an admin has reviewed it).
        static::saving(function (self $city): void {
            if ($city->curation_state === 'discovered' && $city->isDirty(['intro', 'seo_title', 'seo_description', 'featured', 'hidden'])) {
                $city->curation_state = 'curated';
            }
        });

        // A hub is deleted only while no place points at it, merged
        // tombstones included. Until 2026-12-06 a plain delete failed with a
        // raw foreign-key violation on the first place or learned alias, and
        // a hub holding only tombstones looked empty to the scoped relation
        // every check used. A hub that still has places is retired by
        // CityMergeService, which moves them first. Members do not stand in
        // the way: users.home_city_id is ON DELETE SET NULL, so they lose
        // the hub and keep their row (K023).
        static::deleting(function (self $city): void {
            $places = $city->locationsIncludingMerged()->count();

            if ($places > 0) {
                throw CityInUse::cannotDelete($places);
            }

            // Aliases are derived from the hub — spellings learned because
            // they resolve to it. They go with it, as its cells do; unlike
            // the cells' key, theirs refuses the delete until they are gone.
            $city->aliases()->delete();
        });
    }

    /**
     * Locations linked to this city — the evidence behind the hub. The
     * link (locations.city_id) is written by CityRegistryService::linkToCity()
     * and CityMergeService::merge() only.
     *
     * @return HasMany<Location, $this>
     */
    public function locations(): HasMany
    {
        return $this->hasMany(Location::class);
    }

    /**
     * Every place linked to this city, merged tombstones included. A
     * tombstone keeps its city_id and the foreign key refuses the hub's
     * deletion while any row points at it — locations() hides tombstones and
     * would report such a hub empty. The merge service and the deletion
     * guard both read this shape, so it lives here once.
     *
     * @return HasMany<Location, $this>
     */
    public function locationsIncludingMerged(): HasMany
    {
        return $this->locations()->withoutGlobalScope('unmerged');
    }

    /**
     * The members whose home area is this hub (users.home_city_id, written
     * only by HomeAreaService).
     *
     * @return HasMany<User, $this>
     */
    public function members(): HasMany
    {
        return $this->hasMany(User::class, 'home_city_id');
    }

    /**
     * What a deletion touches. Places stand in the way (deletionSummary is
     * what the deleting hook and the admin's Delete actions consult);
     * members lose the hub as their home area and are told so beforehand.
     *
     * @return array{places: int, members: int}
     */
    public function deletionSummary(): array
    {
        return [
            'places' => $this->locationsIncludingMerged()->count(),
            'members' => $this->members()->count(),
        ];
    }

    /**
     * Confirmed alternative spellings (D174) — created by merges, ranked
     * first by the city suggest endpoint.
     *
     * @return HasMany<CityAlias, $this>
     */
    public function aliases(): HasMany
    {
        return $this->hasMany(CityAlias::class);
    }

    /**
     * The geohash-5 cells that resolve to this city — the cell-to-city
     * cache in front of the geocoder (D359).
     *
     * @return HasMany<CityCell, $this>
     */
    public function cells(): HasMany
    {
        return $this->hasMany(CityCell::class);
    }

    /**
     * The hub's name for a reader: the display-name entry of their locale
     * when one is set, else the registry name (D390).
     */
    public function displayName(?string $locale = null): string
    {
        return LocalizedName::for($this->displayNames(), $this->city, $locale);
    }

    /**
     * The hub's names per locale, without empty entries.
     *
     * @return array<string, string>
     */
    public function displayNames(): array
    {
        return LocalizedName::clean($this->getTranslations('display_name'));
    }

    /**
     * Whether this row is one canonical OSM object (D359) rather than a
     * legacy cluster that has not been claimed yet. osm_id is the marker:
     * it is also the predicate of the partial unique index on the OSM
     * triple, so a row either has an identity or does not.
     */
    public function hasCanonicalIdentity(): bool
    {
        return $this->osm_id !== null;
    }
}
