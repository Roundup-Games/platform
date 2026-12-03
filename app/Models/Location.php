<?php

namespace App\Models;

use App\Dto\BBox;
use App\Enums\VenueType;
use App\Models\Concerns\HasEntitySeo;
use App\Models\Concerns\HasPlatformUuid;
use App\Models\Concerns\UnmergedScope;
use App\Services\Geohash;
use App\Services\LocationDisclosureService;
use App\Services\ProximityQuery;
use App\Services\SlugService;
use App\Support\Country;
use Database\Factories\LocationFactory;
use Escalated\Laravel\Concerns\PresentsAsTicketSubject;
use Escalated\Laravel\Contracts\TicketSubject;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use RalphJSmit\Laravel\SEO\SchemaCollection;
use RalphJSmit\Laravel\SEO\Support\HasSEO;
use RalphJSmit\Laravel\SEO\Support\SEOData;
use Spatie\SchemaOrg\LocalBusiness;
use Spatie\SchemaOrg\PostalAddress;
use Spatie\Translatable\HasTranslations;

/**
 * @property string $id
 * @property string $name
 * @property string|null $slug
 * @property string|null $description
 * @property string|null $address
 * @property string|null $city
 * @property string|null $postal_code
 * @property string|null $country
 * @property string|null $latitude
 * @property string|null $longitude
 * @property string|null $geohash_4
 * @property string|null $city_id
 * @property string|null $place_id
 * @property string|null $source
 * @property array<string, mixed>|null $metadata
 * @property bool $is_verified
 * @property VenueType|null $venue_type
 * @property array<string, mixed>|null $venue_metadata
 * @property string|null $website_url
 * @property string|null $managed_by
 * @property string|null $venue_notes
 * @property float|null $average_rating
 * @property int $review_count
 * @property float|null $distance_km Virtual Haversine distance from the viewer; set by proximity listings (directory, hubs)
 * @property string $drift_status
 * @property Carbon|null $drift_detected_at
 * @property array<string, mixed>|null $drift_metadata
 * @property string|null $osm_type One letter: N, W or R (Nominatim node / way / relation) — the OSM object (D357)
 * @property int|null $osm_id The OSM object's id
 * @property string|null $osm_class The OSM object's class (Nominatim `class`)
 * @property string|null $wikidata_id Wikidata Q-id of the same object
 * @property string|null $merged_into_id The surviving venue of a merged tombstone (D358)
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Location extends Model implements TicketSubject
{
    /** A host-entered row: reusable through dedupe, never listed publicly, no page (D358). */
    public const VENUE_STATUS_SUGGESTED = 'suggested';

    /** Reached through admin approval, a venue proposal or a claim — the is_verified gate. */
    public const VENUE_STATUS_VERIFIED = 'verified';

    /** A tombstone pointing at the surviving venue; its id and slug keep resolving. */
    public const VENUE_STATUS_MERGED = 'merged';

    /** A row the back office created on the admin Location page — verified from the start (D358). */
    public const SOURCE_ADMIN = 'admin';

    use HasEntitySeo;

    /** @use HasFactory<LocationFactory> */
    use HasFactory;

    use HasPlatformUuid;
    // Location has no public-facing route; ticketSubjectUrl() returns null
    // (the trait default), so subjects render without a link in the ticket UI.

    use HasSEO;
    use HasTranslations;
    use PresentsAsTicketSubject;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'name',
        'slug',
        'description',
        'address',
        'city',
        'postal_code',
        'country',
        'latitude',
        'longitude',
        'geohash_4',
        'place_id',
        'source',
        'metadata',
        'is_verified',
        'venue_type',
        'venue_notes',
        'website_url',
        'managed_by',
        'venue_metadata',
        'average_rating',
        'review_count',
        'drift_status',
        'drift_detected_at',
        'drift_metadata',
        'osm_type',
        'osm_id',
        'osm_class',
        'wikidata_id',
        'merged_into_id',
    ];

    /** @var array<int, string> */
    public array $translatable = ['seo_title', 'seo_description'];

    protected function casts(): array
    {
        return [
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'metadata' => 'array',
            'is_verified' => 'boolean',
            'venue_type' => VenueType::class,
            'venue_metadata' => 'array',
            'average_rating' => 'decimal:2',
            'review_count' => 'integer',
            'drift_status' => 'string',
            'drift_detected_at' => 'datetime',
            'drift_metadata' => 'array',
            'osm_id' => 'integer',
        ];
    }

    // ── Model Events ───────────────────────────────────

    protected static function booted(): void
    {
        // Merged tombstones are invisible to every query by default (D358;
        // see UnmergedScope). Readers that must see one opt out explicitly
        // with withoutGlobalScope('unmerged') — the slug redirect, the merge
        // service, the admin lifecycle view, the intake's identity match.
        static::addGlobalScope('unmerged', new UnmergedScope);

        static::saving(function (self $location) {
            if ($location->latitude !== null && $location->longitude !== null) {
                $location->geohash_4 = Geohash::tilePrefix(
                    (float) $location->latitude,
                    (float) $location->longitude,
                    4
                );
            }

            // Auto-generate a resolvable slug for every public-venue-page-
            // eligible location — the forward-looking invariant that the one-
            // time 2026_06_15 / 2026_06_16 backfills only established for rows
            // that existed at deploy time. Without this, any venue verified or
            // claimed AFTER those migrations shipped with slug = null and was
            // silently invisible across the whole platform: <x-venue-link>
            // rendered nothing, /venue/{slug} 404'd, and the venues sitemap
            // omitted it. (The Yorckschlösschen path: venue created, later
            // verified by an admin in Filament -> an UPDATE, not a create, so
            // this hook MUST fire on save generally, not just on create.)
            //
            // Never overwrite an existing slug: public URLs, SEO, and the
            // sitemap must stay stable on rename, and the backfills stay
            // idempotent. Only fills when empty, so the rule is safe to run
            // repeatedly. Eligibility is delegated to the single authority -
            // LocationDisclosureService::isPublicVenuePage() - so "which
            // locations get a slug" can never drift from "which get a public
            // page / a clickable name / a sitemap entry".
            //
            // A merged tombstone never gets one generated (D358): it keeps
            // the slug it had, so old URLs resolve through the redirect, and
            // isMerged() is checked first because the merge writes the
            // tombstone through this very hook. A suggested row — unverified,
            // unmanaged — fails isPublicVenuePage() and stays slug-less.
            if (! $location->isMerged()
                && ! filled($location->slug)
                && filled($location->name)
                && app(LocationDisclosureService::class)->isPublicVenuePage($location)
            ) {
                // For a brand-new record, `saving` fires BEFORE the `creating`
                // hook that sets the UUID, so the id may still be null here.
                // generateUniqueSlug's $ignoreId only excludes self on UPDATE;
                // a not-yet-persisted row cannot collide with itself, so a
                // null ignoreId is correct and safe for the create path while
                // a real id (present on every existing record) is used on update.
                $ignoreId = $location->exists ? $location->id : null;

                $location->slug = static::generateUniqueSlug($location->name, $ignoreId);
            }
        });

        // Deliberately no `saved` hook (D359, D366): linking a location to
        // its city can need a geocoder request, so it is an explicit call —
        // CityRegistryService::linkToCity() — and never a side effect of
        // saving. No model event reaches the geocoder or the registry.

        // A survivor takes its tombstones with it (D358). merged_into_id is
        // ON DELETE SET NULL, so a bare delete would hand every tombstone
        // back its visibility: a verified duplicate would reappear in the
        // listings and its old URL would serve again, although the venue it
        // resolved to is gone. Each tombstone is deleted as a model so its
        // own observers fire (IndexNow drops the old URL). Chains unwind
        // recursively: deleting the end of a chain deletes the hop before it,
        // whose own deleting hook reaches the one before that.
        static::deleting(function (self $location): void {
            static::withoutGlobalScope('unmerged')
                ->where('merged_into_id', $location->getKey())
                ->get()
                ->each(fn (self $tombstone) => $tombstone->delete());
        });
    }

    /**
     * City text is trimmed on write so no intake surface stores padded
     * values. Trim only: casing and spelling stay as they were entered.
     * The text is a label, never an identity (D359) — the hub link is
     * locations.city_id, written by CityRegistryService::linkToCity().
     * (Classic mutator: the city() name is reserved for the registry
     * relation.)
     */
    protected function setCityAttribute(?string $value): void
    {
        $this->attributes['city'] = is_string($value) ? trim($value) : $value;
    }

    /**
     * Country standard (D173): ISO 3166-1 alpha-3, upper-trimmed on write
     * so no intake surface can reintroduce mixed-case or ISO-2 values.
     */
    protected function setCountryAttribute(?string $value): void
    {
        $this->attributes['country'] = Country::normalize($value);
    }

    // ── Relationships ──────────────────────────────────

    /**
     * The canonical city hub this location is linked to (D359). Written
     * only by CityRegistryService::linkToCity() and
     * CityMergeService::merge(); null until an intake flow links it.
     *
     * @return BelongsTo<City, $this>
     */
    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    /**
     * @return HasMany<Game, $this>
     */
    public function games(): HasMany
    {
        return $this->hasMany(Game::class);
    }

    /**
     * @return HasMany<Campaign, $this>
     */
    public function campaigns(): HasMany
    {
        return $this->hasMany(Campaign::class);
    }

    /**
     * @return HasMany<Event, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(Event::class);
    }

    /**
     * @return HasMany<User, $this>
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function managedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'managed_by');
    }

    /**
     * The venue a tombstone was merged into (D358). Only a merged row
     * carries the key; {@see mergeSurvivor()} is the live venue it resolves
     * to.
     *
     * Read without the `unmerged` global scope on purpose: the target of a
     * tombstone is the one Location read that must see a tombstone when the
     * chain has more than one hop (A → B → C: B is both a survivor and a
     * tombstone). The global scope would otherwise hide B from A's relation.
     *
     * @return BelongsTo<Location, $this>
     */
    public function mergedInto(): BelongsTo
    {
        $relation = $this->belongsTo(self::class, 'merged_into_id');

        $relation->getQuery()->withoutGlobalScope('unmerged');

        return $relation;
    }

    /**
     * Polymorphic venue reviews (reviewable_type = Location).
     *
     * Shares the polymorphic Review model with Game/Campaign reviews
     * (MEM720/D083). Venue reviews set gm_profile_id = null.
     *
     * @return MorphMany<Review, $this>
     */
    public function reviews(): MorphMany
    {
        return $this->morphMany(Review::class, 'reviewable');
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeVerified(Builder $query)
    {
        return $query->where('is_verified', true);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeByVenueType(Builder $query, string $type)
    {
        return $query->where('venue_type', $type);
    }

    // ── Scopes ─────────────────────────────────────────

    /**
     * Scope to locations eligible for a public venue page — the query form of
     * {@see LocationDisclosureService::isPublicVenuePage()} (D079 / MEM717).
     *
     * Verified commercial venues OR admin-managed commercial venues. Private /
     * unverified / `other` / null-type locations are excluded. The commercial-type
     * set is the single source of truth on {@see VenueType::COMMERCIAL_TYPES};
     * this scope and the disclosure service's in-memory check both read it, so
     * the sitemap, the venue 404 gate, and <x-venue-link> can never drift.
     *
     * Callers that need a resolvable slug (sitemap, route) add ->whereNotNull('slug').
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopePublicVenuePage(Builder $query): Builder
    {
        $commercial = VenueType::commercialValues();

        // Verified commercial venues OR admin-managed commercial venues.
        // The two branches are OR'd at the top level; each inner closure is
        // self-contained (the outer query is not referenced inside), so the
        // AND/OR precedence this scope depends on is unambiguous.
        return $query->where(fn ($outer) => $outer
            ->where('is_verified', true)
            ->whereIn('venue_type', $commercial)
            ->orWhere(fn ($inner) => $inner
                ->whereNotNull('managed_by')
                ->whereIn('venue_type', $commercial)
            )
        );
    }

    /**
     * Scope: locations a campaign owner may disclose in a charter
     * (D079) — every location their own campaigns or games already
     * use, plus the campaign's own location (which may predate their
     * ownership of that campaign).
     *
     * The single source of this shape: the charter composer's venue
     * picker and CharterService's disclosure gate MUST resolve through
     * here, so the picker can never offer a venue the gate refuses (or
     * drift into leaking one it withholds).
     *
     * @param  Builder<static>  $query
     * @param  string  $ownerId  the campaign owner's user id
     * @param  string|null  $campaignLocationId  the chartering campaign's location, null when unplaced
     * @return Builder<static>
     */
    public function scopeDisclosableTo(Builder $query, string $ownerId, ?string $campaignLocationId): Builder
    {
        return $query->where(function (Builder $query) use ($ownerId, $campaignLocationId): void {
            $query->whereHas('campaigns', fn (Builder $campaigns): Builder => $campaigns->where('owner_id', $ownerId))
                ->orWhereHas('games', fn (Builder $games): Builder => $games->where('owner_id', $ownerId))
                ->when($campaignLocationId !== null, fn (Builder $q): Builder => $q->orWhere('id', $campaignLocationId));
        });
    }

    /**
     * Scope to locations within a bounding box — a radius box, delegated to
     * its one home (ProximityQuery::applyBoundingBox, INV-2).
     *
     * No production caller today: the radius paths search through
     * ProximityQuery and discovery directly. Kept for callers that already
     * hold a box.
     *
     * @param  Builder<static>  $query
     * @param  float  $minLat  Southern boundary latitude
     * @param  float  $maxLat  Northern boundary latitude
     * @param  float  $minLng  Western boundary longitude
     * @param  float  $maxLng  Eastern boundary longitude
     * @return Builder<static>
     */
    public function scopeWithinBounds(Builder $query, float $minLat, float $maxLat, float $minLng, float $maxLng): Builder
    {
        return ProximityQuery::applyBoundingBox(
            $query,
            new BBox(minLat: $minLat, maxLat: $maxLat, minLng: $minLng, maxLng: $maxLng),
        );
    }

    public function isVenue(): bool
    {
        return $this->is_verified;
    }

    // Note: getRouteKeyName() is intentionally NOT overridden to 'slug'.
    // Public venue pages are slug-routed, but they resolve the slug explicitly
    // via VenueDetail::mount()'s Location::where('slug', $slug)->firstOrFail(),
    // and every venues.detail URL is generated with an explicit 'slug' key —
    // neither path uses implicit route-model-binding. Overriding the route key
    // to 'slug' here breaks the Filament admin LocationResource: most locations
    // carry a null slug (only verified/managed commercial venues get one), so
    // the admin table cannot build edit-route URLs and throws a ViewException
    // ("Missing parameter: record"). The default 'id' route key is always
    // present and is what Filament needs. Do not re-add a 'slug' override.

    // ── Slug Generation ────────────────────────────────

    /**
     * Generate a URL-friendly slug from a name.
     *
     * Delegates to {@see SlugService::generate()} — the single shared slug
     * algorithm (User and Location must slug byte-identically; the former
     * byte-identical duplicate of User::generateSlug lives there now).
     */
    public static function generateSlug(string $name): string
    {
        return SlugService::generate($name);
    }

    /**
     * Generate a unique slug for the given name, appending incremental digits on collision.
     *
     * Delegates to {@see SlugService::unique()} — the single shared uniqueness
     * loop (Location fallback: 'venue').
     *
     * The probe sees tombstones too: a merged venue keeps its slug so the old
     * URL keeps resolving (D358), and locations_slug_unique is unique over
     * every row — a probe behind the `unmerged` scope would hand a new venue
     * a tombstone's slug and the insert would fail on the constraint.
     */
    public static function generateUniqueSlug(string $name, ?string $ignoreId = null): string
    {
        return SlugService::unique(
            static::query()->withoutGlobalScope('unmerged'),
            'slug',
            $name,
            'venue',
            $ignoreId,
        );
    }

    // ── Lifecycle (D358) ───────────────────────────────

    /**
     * True for a merged tombstone: the row points at its surviving venue and
     * the `unmerged` global scope keeps it out of every listing.
     */
    public function isMerged(): bool
    {
        return $this->merged_into_id !== null;
    }

    /**
     * The lifecycle state of the row (D358), derived — there is no status
     * column.
     *
     *   merged     a tombstone pointing at the surviving venue
     *   verified   is_verified — the gate for public venue pages
     *   suggested  everything else: entered by a host, reusable through
     *              dedupe, never listed publicly, no page
     *
     * A suggested row is therefore neither verified nor merged, and merged
     * wins over verified because a tombstone keeps the is_verified it had.
     *
     * @return 'suggested'|'verified'|'merged'
     */
    public function venueStatus(): string
    {
        if ($this->isMerged()) {
            return self::VENUE_STATUS_MERGED;
        }

        if ($this->is_verified) {
            return self::VENUE_STATUS_VERIFIED;
        }

        return self::VENUE_STATUS_SUGGESTED;
    }

    /**
     * The live venue a tombstone resolves to: merged_into_id followed to the
     * end of the chain, read past the `unmerged` scope because every hop but
     * the last is itself a tombstone.
     *
     * Null for a row that is not merged, for a dangling pointer, or for a
     * cycle — a broken chain resolves to nothing rather than looping.
     */
    public function mergeSurvivor(): ?self
    {
        if (! $this->isMerged()) {
            return null;
        }

        $seen = [$this->id => true];
        $current = $this;

        while ($current->isMerged()) {
            $nextId = $current->merged_into_id;

            if ($nextId === null || isset($seen[$nextId])) {
                return null;
            }

            $seen[$nextId] = true;

            $next = static::withoutGlobalScope('unmerged')->find($nextId);

            if ($next === null) {
                return null;
            }

            $current = $next;
        }

        return $current;
    }

    // ── Helpers ────────────────────────────────────────

    /**
     * Calculate approximate distance in km to another point using Haversine formula.
     */
    public function distanceTo(float $lat, float $lng): float
    {
        // Delegates to the single canonical Haversine implementation
        // (ProximityQuery::haversineDistance) so the formula lives in one place;
        // previously this method re-derived it with an identical computation
        // (6371km radius, rounded to 2 dp).
        return ProximityQuery::haversineDistance(
            (float) $this->latitude,
            (float) $this->longitude,
            $lat,
            $lng,
        );
    }

    /**
     * Get the full address as a formatted string.
     */
    public function fullAddress(): string
    {
        $parts = array_filter([
            $this->address,
            $this->postal_code !== null && $this->postal_code !== '' ? "{$this->postal_code} {$this->city}" : $this->city,
        ], fn (?string $part): bool => $part !== null && $part !== '');

        return implode(', ', $parts);
    }

    // ── SEO ────────────────────────────────────────────

    /**
     * Dynamic SEO for the public venue page (M053/S02).
     *
     * Safe to emit 'index, follow' unconditionally because getDynamicSEOData()
     * is only rendered for venues that cleared the isPublicVenuePage() 404 gate
     * in VenueDetail::mount() — private/unverified/`other` locations never
     * reach a route that calls seo()->for($location). The LocalBusiness schema
     * mirrors Team's Organization approach (extends Place+Organization so it
     * carries both the address and the business identity).
     */
    public function getDynamicSEOData(): SEOData
    {
        $description = $this->description !== null && $this->description !== ''
            ? Str::limit(strip_tags($this->description), 160)
            : trim("{$this->name}".($this->city !== null && $this->city !== '' ? " — {$this->city}" : '').($this->country !== null && $this->country !== '' ? ", {$this->country}" : ''));

        $schema = SchemaCollection::initialize();

        // A location without a public venue-page slug has no URL to emit —
        // route() with a null slug throws, so url() is set only when the
        // public page exists (D172 made every entitySeoData() call reach
        // this generator, including slug-less rows).
        $business = (new LocalBusiness)->name($this->name);

        if (is_string($this->slug) && $this->slug !== '') {
            $business->url(route('venues.detail', [
                'locale' => app()->getLocale(),
                'slug' => $this->slug,
            ]));
        }

        // The schema description is only meaningful when content exists — an
        // empty value would produce a useless description node, and the
        // LocalBusiness::description() type contract is non-nullable anyway.
        if ($this->description !== null && $this->description !== '') {
            $business->description(Str::limit(strip_tags($this->description), 500));
        }

        // Address: emit a PostalAddress ONLY for verified commercial venues.
        // Verified venues resolve to the Exact address rung for every viewer, so
        // the structured data matches what <x-location-display> renders. A
        // managed-but-unverified commercial venue resolves to the Area rung for
        // strangers ("In your area" — no address shown), so emitting a full
        // PostalAddress here would make the indexed JSON-LD strictly more
        // permissive than the HTML. The VenueDetail route gate already
        // guarantees a commercial type, so is_verified alone is the
        // discriminator (mirrors isVerifiedCommercialVenue).
        if ($this->is_verified) {
            $address = (new PostalAddress);
            if ($this->address !== null && $this->address !== '') {
                $address->streetAddress($this->address);
            }
            if ($this->postal_code !== null && $this->postal_code !== '') {
                $address->postalCode($this->postal_code);
            }
            if ($this->city !== null && $this->city !== '') {
                $address->addressLocality($this->city);
            }
            if ($this->country !== null && $this->country !== '') {
                $address->addressCountry($this->country);
            }
            $business->address($address);
        }

        $sameAs = [];
        if (($safeUrl = safe_url($this->website_url)) !== null) {
            $sameAs[] = $safeUrl;
        }
        if ($sameAs !== []) {
            $business->sameAs($sameAs);
        }

        $schema->push($business->toArray());

        return new SEOData(
            title: $this->name,
            description: $description !== '' ? $description : null,
            robots: 'index, follow',
            schema: $schema,
        );
    }
}
