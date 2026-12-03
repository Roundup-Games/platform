<?php

namespace App\Console\Commands;

use App\Models\City;
use App\Services\CityMergeService;
use App\Services\CityRegistryService;
use App\Services\GeocodingService;
use App\Services\HomeAreaService;
use App\Support\CityNormalizer;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use UnexpectedValueException;

/**
 * One-time canonical hub rebuild (D359, M086 / S02-T04).
 *
 * The registry used to be keyed on typed text plus a geohash region, so one
 * city became several hubs whenever coordinates did not belong to the typed
 * name (production: 14 rows, 9 of them standing for 4 cities, several with
 * the wrong country). This command rebuilds the registry around canonical
 * identities: the OpenStreetMap object a name resolves to.
 *
 * One group per name — the registry rows grouped by CityNormalizer::key()
 * of their name — and ONE upstream search per group that still holds a row
 * without an identity, by the name of the row that survives. The first
 * city-level result is the group's city. The survivor is the row that holds
 * the bare slug (the group's key) whenever the group has one, otherwise its
 * oldest row: the bare slugs are kept and the suffixed duplicates collapse
 * into them (CityMergeService re-points locations, aliases and cached cells,
 * records every merged slug as an alias and deletes the empty row). The
 * survivor takes the object's identity through
 * CityRegistryService::adoptCanonical(): unlike an interactive claim, the
 * row's country is not matched but corrected, because correcting it is the
 * point of the command.
 *
 * A group is reported and left untouched when
 *  - nothing city-level answers the search (unresolved — a test row, say;
 *    the operator removes it by hand);
 *  - the object is owned by a hub of another group, or the group holds a
 *    canonical row of another object (conflict): which slug survives is
 *    then a human decision, never the command's.
 *
 * Idempotent: a group whose rows all carry one identity — the same OSM
 * object — is reported as canonical and costs no request, so a second run
 * asks only for what is still unresolved; a group whose rows carry more
 * than one object is looked up once and reported as a conflict.
 *
 * Members put on a hub while it carried no centroid — the cut-over
 * (S07) backfills them onto the legacy rows before this runs — get the
 * coordinate columns derived from the centroid as it is now: the survivor
 * of every rebuilt group is refreshed through HomeAreaService, and a
 * merged row's members have followed it to the survivor.
 *
 * --dry-run makes the same lookups — the plan it prints is real — and
 * writes nothing.
 *
 * Not scheduled: run it once, supervised, after the D359 deploy.
 *
 * Usage:
 *   php artisan cityhubs:rebuild-canonical --dry-run
 *   php artisan cityhubs:rebuild-canonical
 *
 * @phpstan-type Counts array{groups: int, merged: int, merged_rows: int, adopted: int, canonical: int, unresolved: int, conflict: int}
 * @phpstan-type Outcome array{status: 'merged'|'adopted'|'canonical'|'unresolved'|'conflict', line: string, merged_rows: int}
 */
#[Signature('cityhubs:rebuild-canonical {--dry-run : Look every group up and print the plan, writing nothing}')]
#[Description('One-time rebuild of the city registry around canonical identities: bare slugs stay, suffixed duplicates collapse into them (D359)')]
class RebuildCanonicalCityHubs extends Command
{
    /** The countries the platform serves, in the alpha-3 form GeocodingService takes. */
    private const COUNTRIES = ['DEU', 'AUT', 'CHE'];

    public function handle(CityRegistryService $registry, CityMergeService $merger, GeocodingService $geocoding, HomeAreaService $homeAreas): int
    {
        $startedAt = now();
        $dryRun = $this->option('dry-run');

        $counts = self::noCounts();

        if ($dryRun) {
            $this->line('Dry run: every group is looked up, nothing is written.');
        }

        foreach ($this->groups() as $key => $rows) {
            $outcome = $this->rebuild($registry, $merger, $geocoding, $homeAreas, $key, $rows, $dryRun);

            $counts['groups']++;
            $counts[$outcome['status']]++;
            $counts['merged_rows'] += $outcome['merged_rows'];

            $this->line($outcome['line']);
        }

        $durationMs = (int) $startedAt->diffInMilliseconds(now());

        Log::info('cityhub.rebuild', $counts + ['dry_run' => $dryRun, 'duration_ms' => $durationMs]);

        $this->info(sprintf(
            '%d group(s): %d merged (%d row(s) collapsed), %d adopted, %d already canonical, %d unresolved, %d conflict(s).%s',
            $counts['groups'],
            $counts['merged'],
            $counts['merged_rows'],
            $counts['adopted'],
            $counts['canonical'],
            $counts['unresolved'],
            $counts['conflict'],
            $dryRun ? ' Dry run: nothing was written.' : '',
        ));

        return self::SUCCESS;
    }

    /**
     * Zero counts — a fresh array on every call, because a command
     * instance outlives one run.
     *
     * @return Counts
     */
    private static function noCounts(): array
    {
        return [
            'groups' => 0,
            'merged' => 0,
            'merged_rows' => 0,
            'adopted' => 0,
            'canonical' => 0,
            'unresolved' => 0,
            'conflict' => 0,
        ];
    }

    /**
     * Every registry row by the key of its name — CityNormalizer::key()
     * folds München and Muenchen together — each group oldest row first and
     * the groups in key order, so a run and its report are deterministic.
     *
     * @return Collection<string, Collection<int, City>>
     */
    private function groups(): Collection
    {
        return City::query()
            ->orderBy('created_at')
            ->orderBy('slug')
            ->get()
            ->toBase()
            ->groupBy(fn (City $row): string => CityNormalizer::key($row->city))
            ->sortKeys();
    }

    /**
     * Rebuild one group — a name and every registry row that carries it —
     * and say what became of it, or what would.
     *
     * @param  Collection<int, City>  $rows  oldest row first, never empty
     * @return Outcome
     */
    private function rebuild(CityRegistryService $registry, CityMergeService $merger, GeocodingService $geocoding, HomeAreaService $homeAreas, string $key, Collection $rows, bool $dryRun): array
    {
        // A group that already is one canonical city costs no request.
        if ($rows->every(fn (City $row): bool => $row->hasCanonicalIdentity())
            && $rows->unique(fn (City $row): string => self::objectKey($row))->count() === 1) {
            return ['status' => 'canonical', 'line' => "canonical   {$key}", 'merged_rows' => 0];
        }

        $survivor = $this->survivor($key, $rows);
        $others = $rows->reject(fn (City $row): bool => $row->is($survivor))->values();

        // ONE lookup per group, by the name of the row that survives.
        $candidates = $geocoding->searchCities($survivor->city, self::COUNTRIES);

        if ($candidates === []) {
            return [
                'status' => 'unresolved',
                'line' => "unresolved  {$key} ({$survivor->city}): no city-level result, left untouched",
                'merged_rows' => 0,
            ];
        }

        $lookup = $candidates[0];
        $owner = $registry->findCanonical($lookup);

        $conflict = $this->conflict($rows, $owner);

        if ($conflict !== null) {
            return ['status' => 'conflict', 'line' => "conflict    {$key}: {$conflict}; left untouched", 'merged_rows' => 0];
        }

        $city = self::describe($lookup);

        $outcome = $others->isEmpty()
            ? ['status' => 'adopted', 'line' => "adopt       {$key}: {$city}", 'merged_rows' => 0]
            : ['status' => 'merged', 'line' => "merge       {$key} <- {$others->pluck('slug')->implode(', ')}: {$city}", 'merged_rows' => $others->count()];

        if ($dryRun) {
            return $outcome;
        }

        // All or nothing for the group.
        DB::transaction(function () use ($registry, $merger, $survivor, $others, $owner, $lookup): void {
            // The group's own canonical row is the same city. It collapses
            // into the survivor first, which frees the identity for it.
            if ($owner !== null && ! $owner->is($survivor)) {
                $merger->merge(self::saved($owner), self::saved($survivor));
            }

            $target = self::saved($survivor);

            if (! $target->hasCanonicalIdentity()) {
                $registry->adoptCanonical($target, $lookup);
            }

            foreach ($others as $other) {
                if ($owner === null || ! $other->is($owner)) {
                    $merger->merge(self::saved($other), self::saved($target));
                }
            }
        });

        // The survivor now carries the object's centroid. Every member at
        // hub precision on it — put there while it had none, or moved to it
        // by a merge above — gets the columns derived from that centroid.
        $homeAreas->refreshHubPrecision(self::saved($survivor));

        return $outcome;
    }

    /**
     * The row a group survives as (D359): the one holding the bare slug —
     * the group's key — whenever the group has one, otherwise its oldest
     * row. The bare slugs are kept; the suffixed duplicates collapse into
     * them.
     *
     * @param  Collection<int, City>  $rows  oldest row first, never empty
     */
    private function survivor(string $key, Collection $rows): City
    {
        return $rows->first(fn (City $row): bool => $row->slug === $key)
            ?? $rows->first()
            ?? throw new UnexpectedValueException('A group of registry rows is never empty.');
    }

    /**
     * Why the group cannot be rebuilt as planned, or null when it can.
     *
     * The registry never holds two rows for one object, and a canonical row
     * is never folded into another city's identity. So a group waits for a
     * human when
     *  - the object is owned by a hub of another group: a second name for
     *    the same city, and which slug survives is not the command's call;
     *  - the survivor, or any other row of the group, already carries
     *    another object's identity: the name means two cities here.
     *
     * The owner may sit inside the group: that is the same city, and it
     * collapses into the survivor, which then takes over its identity.
     *
     * @param  Collection<int, City>  $rows  the whole group
     */
    private function conflict(Collection $rows, ?City $owner): ?string
    {
        if ($owner !== null && ! $rows->contains(fn (City $row): bool => $row->is($owner))) {
            return "its city is already {$owner->slug}, a hub of another name";
        }

        $foreign = $rows->first(fn (City $row): bool => $row->hasCanonicalIdentity() && ($owner === null || ! $row->is($owner)));

        return $foreign === null ? null : "{$foreign->slug} already is another city";
    }

    /**
     * The OSM object a row carries, in the form the registry identifies it by
     * (CityRegistryService::findByTriple): type, id and class.
     */
    private static function objectKey(City $row): string
    {
        return "{$row->osm_type}:{$row->osm_id}:{$row->osm_class}";
    }

    /**
     * A candidate for the plan: its name, country and OSM object, in the
     * form the registry stores them.
     *
     * @param  array<string, mixed>  $lookup  one element of what GeocodingService::searchCities() returns
     */
    private static function describe(array $lookup): string
    {
        $name = $lookup['name'] ?? null;
        $country = $lookup['country_code'] ?? null;
        $type = $lookup['osm_type'] ?? null;
        $osmId = $lookup['osm_id'] ?? null;

        return sprintf(
            '%s, %s, %s%d',
            is_string($name) ? $name : '?',
            is_string($country) ? $country : '---',
            is_string($type) ? Str::upper(Str::substr($type, 0, 1)) : '',
            is_int($osmId) ? $osmId : 0,
        );
    }

    /**
     * The row as it is in the database now — a merge re-points rows and
     * deletes sources with mass updates, so a row read at the start of the
     * run is stale by the time it is written.
     */
    private static function saved(City $row): City
    {
        return $row->fresh() ?? throw new UnexpectedValueException("The city row {$row->slug} vanished during the rebuild.");
    }
}
