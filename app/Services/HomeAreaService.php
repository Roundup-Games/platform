<?php

namespace App\Services;

use App\Dto\HomeArea;
use App\Enums\HomeAreaPrecision;
use App\Jobs\UpdateUserDiscoveryCache;
use App\Models\City;
use App\Models\User;
use BackedEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * The single writer of a member's home area (D351, D352).
 *
 * A home area is a city hub plus, optionally, one geohash-5 cell. It lives
 * on the user row; nothing else writes the home_* columns. A member's raw
 * device fix never reaches this service — a caller snaps it to a cell
 * first — so the most precise thing ever stored is a cell centre.
 *
 * Every write fills every home column at once: the coordinates at the
 * column's seven decimals, the tiles derived from exactly those stored
 * coordinates (a stored point always lies inside its own tile, which the
 * tile queries rely on), the source and the time. A write that moves the
 * member then does what a change of position has always triggered
 * (Profile/Show did this until S04): the discovery cache refresh, the
 * dashboard invalidations, and — so a hub page never shows a stale member
 * count — the cached resolution of both hubs, the one the member left and
 * the one they joined. A write that leaves them exactly where they were (the
 * same hub, or the same cell) is quiet beyond its own row (R022).
 *
 * No log line written here carries a coordinate.
 *
 * @phpstan-type Placement array{home_latitude: string|null, home_longitude: string|null, home_geohash_4: string|null, home_geohash_5: string|null}
 * @phpstan-type Position array{city_id: string|null, geohash_4: string|null}
 */
class HomeAreaService
{
    /** The member's device located the cell (D352: snapped, then discarded). */
    public const SOURCE_BROWSER = 'browser';

    /** The member picked the hub or the cell: a suggestion, the list or a search. */
    public const SOURCE_DECLARED = 'declared';

    /** The cut-over moved a member's legacy location onto a hub (S07). */
    public const SOURCE_IMPORT = 'import';

    private const SOURCES = [self::SOURCE_BROWSER, self::SOURCE_DECLARED, self::SOURCE_IMPORT];

    /** Every column a home area occupies — what clear() empties. */
    private const COLUMNS = [
        'home_city_id',
        'home_precision',
        'home_latitude',
        'home_longitude',
        'home_geohash_4',
        'home_geohash_5',
        'home_district',
        'home_source',
        'home_set_at',
    ];

    /**
     * The columns that place a member — what "the same position" means
     * for the change triggers: one hub, at one precision, on one point. The
     * district, the source and the time say how and when the area was set,
     * not where the member is.
     */
    private const POSITION_COLUMNS = [
        'home_city_id',
        'home_precision',
        'home_latitude',
        'home_longitude',
        'home_geohash_4',
        'home_geohash_5',
    ];

    private const TILE_LENGTH = 4;

    private const CELL_LENGTH = 5;

    private const DISTRICT_MAX_LENGTH = 64;

    public function __construct(
        private readonly CityRegistryService $registry,
        private readonly GeocodingService $geocoding,
        private readonly CityDirectoryService $cityDirectory,
        private readonly DashboardCacheService $dashboardCache,
    ) {}

    /**
     * Put a member on a hub. The stored coordinates are the hub's centroid,
     * or nothing while the hub carries none — a legacy registry row does
     * not, until the rebuild adopts it; refreshHubPrecision() then fills
     * the derived columns in.
     *
     * @throws InvalidArgumentException when the member or the hub was never saved, or the source is unknown
     */
    public function setHub(User $user, City $city, string $source): HomeArea
    {
        self::assertSource($source);
        self::assertSaved($user, 'member');
        self::assertSaved($city, 'city');

        return $this->store(
            $user,
            $city,
            HomeAreaPrecision::Hub,
            self::placedAt(
                $city->latitude === null ? null : sprintf('%.7F', (float) $city->latitude),
                $city->longitude === null ? null : sprintf('%.7F', (float) $city->longitude),
            ),
            null,
            $source,
        );
    }

    /**
     * Refine a member's hub to one geohash-5 cell. The stored coordinates
     * are the cell's centre and the district is whatever Nominatim returns
     * for that centre — a miss leaves it null and is not an error.
     *
     * The cell is validated before anything is looked up, and it has to be
     * the chosen city's: a cell is resolved to a hub exactly as an intake
     * flow resolves one (CityRegistryService::resolveForCell), and a cell
     * that lies in another hub is refused.
     *
     * @throws InvalidArgumentException when the cell is not five characters of the geohash alphabet, when it resolves to no city or to another city than the chosen one, when the member or the hub was never saved, or when the source is unknown
     */
    public function setNeighborhood(User $user, City $city, string $cell, string $source): HomeArea
    {
        self::assertSource($source);
        self::assertSaved($user, 'member');
        self::assertSaved($city, 'city');

        // The length here; the alphabet is Geohash's to judge — cellCentre()
        // rejects a character outside the base-32 alphabet.
        if (strlen($cell) !== self::CELL_LENGTH) {
            throw new InvalidArgumentException('A neighborhood is a 5-character geohash cell.');
        }

        $centre = Geohash::cellCentre($cell);

        $hub = $this->registry->resolveForCell($cell);

        if ($hub === null) {
            throw new InvalidArgumentException('The neighborhood cell could not be resolved to a city.');
        }

        if (! $hub->is($city)) {
            throw new InvalidArgumentException('The neighborhood cell lies in another city than the chosen one.');
        }

        $district = $this->geocoding->reverseDistrict($centre['lat'], $centre['lng']);

        return $this->store(
            $user,
            $city,
            HomeAreaPrecision::Neighborhood,
            self::placedAt(sprintf('%.7F', $centre['lat']), sprintf('%.7F', $centre['lng'])),
            $district === null ? null : Str::limit($district, self::DISTRICT_MAX_LENGTH, ''),
            $source,
        );
    }

    /**
     * Take a member's home area away: every home column becomes null.
     * A member without an area is left alone — nothing is written, logged
     * or dispatched.
     *
     * @throws InvalidArgumentException when the member was never saved
     */
    public function clear(User $user): void
    {
        self::assertSaved($user, 'member');

        $stored = $this->storedArea($user);

        if ($stored === null || self::isEmpty($stored)) {
            return;
        }

        $previous = self::positionOf($stored);

        $user->forceFill(array_fill_keys(self::COLUMNS, null))->save();
        $user->unsetRelation('homeCity');

        Log::info('home_area.cleared', [
            'user_id' => to_string_id($user->getKey()),
            'city_id' => $previous['city_id'],
            'precision' => $stored->home_precision?->value,
        ]);

        $this->positionChanged($user, $previous);
    }

    /**
     * Re-derive the coordinate columns of every member at hub precision on
     * a city from the city's centroid as it is now — one mass update, no
     * model event — and return how many members the city has.
     *
     * A city gains its centroid after members were put on it: that is the
     * production order, because the cut-over (S07) backfills members onto
     * the legacy registry rows before the rebuild adopts those rows.
     * Members at neighborhood precision keep their cell: a cell does not
     * depend on the centroid. Nothing is invalidated or dispatched here: a
     * bulk path is no member's own change, and the scheduled discovery
     * sweep (SweepActiveDiscoveryCaches) refreshes the members' caches.
     *
     * @throws InvalidArgumentException when the city was never saved, or its row is gone
     */
    public function refreshHubPrecision(City $city): int
    {
        // The centroid as it is now, from the row: the caller's instance can
        // be stale — a rebuild adopts a row after loading it.
        $city = $city->fresh() ?? throw new InvalidArgumentException('Only a saved city can carry a home area.');

        $members = User::query()
            ->whereBelongsTo($city, 'homeCity')
            ->where('home_precision', HomeAreaPrecision::Hub->value)
            ->update(self::placedAt(
                $city->latitude === null ? null : sprintf('%.7F', (float) $city->latitude),
                $city->longitude === null ? null : sprintf('%.7F', (float) $city->longitude),
            ));

        Log::info('home_area.hub_refreshed', [
            'city_id' => to_string_id($city->getKey()),
            'members' => $members,
        ]);

        return $members;
    }

    /**
     * Move every member of one hub to another — what a merge of two rows
     * of the same city calls before the emptied row is deleted (D174), so
     * a member never loses their area to a merge. Their derived columns
     * follow the surviving hub's centroid, as refreshHubPrecision() computes
     * them. Returns how many members moved.
     *
     * @throws InvalidArgumentException when one of the cities was never saved
     */
    public function moveHub(City $from, City $to): int
    {
        self::assertSaved($from, 'city');
        self::assertSaved($to, 'city');

        if ($from->is($to)) {
            return 0;
        }

        $moved = User::query()
            ->whereBelongsTo($from, 'homeCity')
            ->update(['home_city_id' => $to->getKey()]);

        $this->refreshHubPrecision($to);

        return $moved;
    }

    /**
     * Write a set home area — every column at once — then do what every
     * change of a member's position triggers.
     *
     * @param  Placement  $placement
     *
     * @throws UnexpectedValueException when the row does not hold the area right after it was written
     */
    private function store(User $user, City $city, HomeAreaPrecision $precision, array $placement, ?string $district, string $source): HomeArea
    {
        // Database truth: the caller's instance can be stale, and a row that
        // is gone must not be reported as holding an area.
        $stored = $this->storedArea($user)
            ?? throw new UnexpectedValueException('The member row no longer exists.');

        $previous = self::positionOf($stored);

        $user->forceFill([
            ...$placement,
            'home_city_id' => $city->getKey(),
            'home_precision' => $precision->value,
            'home_district' => $district,
            'home_source' => $source,
            'home_set_at' => now(),
        ])->save();

        // The relation is set, not loaded: the caller's instance leaves in
        // step with the row without a query.
        $user->setRelation('homeCity', $city);

        Log::info('home_area.set', [
            'user_id' => to_string_id($user->getKey()),
            'city_id' => to_string_id($city->getKey()),
            'precision' => $precision->value,
            'source' => $source,
        ]);

        // The member was moved only when the position differs from the row's
        // — a re-confirmation of the same hub or the same cell rewrites the
        // row (source, time) and nothing else (R022).
        if (self::positionSignature($user) !== self::positionSignature($stored)) {
            $this->positionChanged($user, $previous);
        }

        return $user->homeArea()
            ?? throw new UnexpectedValueException('A member holds no home area right after one was written.');
    }

    /**
     * What a change of a member's position has always triggered: the
     * discovery cache refresh, the dashboard invalidations Profile/Show
     * performed on a location change, and the cached resolution of the hub
     * the member left and of the hub they are on now (the hub page shows a
     * member count, and must not show a stale one).
     *
     * @param  Position  $previous
     */
    private function positionChanged(User $user, array $previous): void
    {
        $userId = to_string_id($user->getKey());

        UpdateUserDiscoveryCache::dispatch($userId, 'location_change');

        $this->dashboardCache->invalidateForUser($userId, ['opportunities']);

        foreach ([$previous['geohash_4'], $user->home_geohash_4] as $tile) {
            if (is_string($tile)) {
                $this->dashboardCache->invalidateTrendingForGeohash($tile);
            }
        }

        $slugs = City::query()
            ->whereKey(array_filter([$previous['city_id'], $user->home_city_id], fn (?string $id): bool => $id !== null))
            ->pluck('slug');

        foreach ($slugs as $slug) {
            if (is_string($slug)) {
                $this->cityDirectory->forget($slug);
            }
        }
    }

    /**
     * The member's home columns as they are in the database — truth, since
     * the caller's instance can be stale — or null when the row is gone.
     */
    private function storedArea(User $user): ?User
    {
        return User::query()->whereKey($user->getKey())->first(self::COLUMNS);
    }

    /**
     * The four coordinate columns a point fills. The coordinates go in at
     * the column's seven decimals, and the tiles are derived from exactly
     * those values: a stored point always lies inside its own tile. A hub
     * without a centroid places its members nowhere.
     *
     * @return Placement
     */
    private static function placedAt(?string $latitude, ?string $longitude): array
    {
        if ($latitude === null || $longitude === null) {
            return ['home_latitude' => null, 'home_longitude' => null, 'home_geohash_4' => null, 'home_geohash_5' => null];
        }

        $lat = (float) $latitude;
        $lng = (float) $longitude;

        return [
            'home_latitude' => $latitude,
            'home_longitude' => $longitude,
            'home_geohash_4' => Geohash::tilePrefix($lat, $lng, self::TILE_LENGTH),
            'home_geohash_5' => Geohash::tilePrefix($lat, $lng, self::CELL_LENGTH),
        ];
    }

    /**
     * The hub and the tile a member's row places them on.
     *
     * @return Position
     */
    private static function positionOf(User $row): array
    {
        return [
            'city_id' => $row->home_city_id === null ? null : to_string_id($row->home_city_id),
            'geohash_4' => $row->home_geohash_4,
        ];
    }

    /**
     * Everything that places a member, as the column stores it — so a row
     * read back and an instance just written compare equal. Read through
     * the casts, as strings.
     *
     * @return array<string, string|null>
     */
    private static function positionSignature(User $row): array
    {
        $signature = [];

        foreach (self::POSITION_COLUMNS as $column) {
            $value = $row->getAttribute($column);

            if ($value instanceof BackedEnum) {
                $value = $value->value;
            }

            $signature[$column] = is_scalar($value) ? (string) $value : null;
        }

        return $signature;
    }

    /**
     * Whether a row's home columns are all empty.
     */
    private static function isEmpty(User $row): bool
    {
        foreach (self::COLUMNS as $column) {
            if ($row->getAttribute($column) !== null) {
                return false;
            }
        }

        return true;
    }

    /**
     * @throws InvalidArgumentException
     */
    private static function assertSource(string $source): void
    {
        if (! in_array($source, self::SOURCES, true)) {
            throw new InvalidArgumentException('The source of a home area is one of: '.implode(', ', self::SOURCES).'.');
        }
    }

    /**
     * @throws InvalidArgumentException
     */
    private static function assertSaved(Model $model, string $what): void
    {
        if (! $model->exists) {
            throw new InvalidArgumentException("Only a saved {$what} can carry a home area.");
        }
    }
}
