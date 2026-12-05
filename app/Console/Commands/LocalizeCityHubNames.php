<?php

namespace App\Console\Commands;

use App\Models\City;
use App\Services\CityRegistryService;
use App\Services\GeocodingService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * One-time catch-up for hub names (D390).
 *
 * A hub that took its OpenStreetMap identity before names per language were
 * part of a lookup (cities.display_name) carries none. This command asks
 * /lookup — many identities per request — what OpenStreetMap calls each such
 * hub in every supported language, hands the answer to
 * CityRegistryService::fillLocalizedName() (languages the hub lacks only;
 * what an admin curated stays) and lets the registry teach the alias book
 * the city's names: "München" then finds a hub stored as "Munich" without a
 * request.
 *
 * Idempotent: a hub is looked up only while it has an identity and no name
 * at all, so a second run asks for nothing. A hub OpenStreetMap does not
 * answer for is reported and stays a candidate — as does one whose lookup
 * got no request slot.
 *
 * --dry-run makes the same lookups — what it prints is real, and the
 * answers are cached — and writes nothing.
 *
 * Not scheduled: run it once, supervised, after the D390 deploy, and again
 * whenever a hub is reported unresolved.
 *
 * Usage:
 *   php artisan cityhubs:localize-names --dry-run
 *   php artisan cityhubs:localize-names
 *
 * @phpstan-import-type City from GeocodingService as CityLookup
 *
 * @phpstan-type Counts array{hubs: int, named: int, languages: int, aliases: int, unchanged: int, unresolved: int}
 */
#[Signature('cityhubs:localize-names {--dry-run : Look every unnamed hub up and print the plan, writing nothing}')]
#[Description('Give identified city hubs their OpenStreetMap names per language, and teach the alias book those names (D390)')]
class LocalizeCityHubNames extends Command
{
    public function handle(CityRegistryService $registry, GeocodingService $geocoding): int
    {
        $startedAt = now();
        $dryRun = $this->option('dry-run') === true;

        $counts = self::noCounts();
        $hubs = $this->unnamedHubs();

        if ($hubs->isEmpty()) {
            $this->info('Every identified hub already carries its names. Nothing to look up.');

            return self::SUCCESS;
        }

        if ($dryRun) {
            $this->line('Dry run: every unnamed hub is looked up, nothing is written.');
        }

        $lookups = self::byIdentity($geocoding->lookupCities(
            $hubs->map(fn (City $hub): array => ['osm_type' => (string) $hub->osm_type, 'osm_id' => (int) $hub->osm_id])->values()->all(),
        ));

        foreach ($hubs as $hub) {
            $counts['hubs']++;

            $lookup = $lookups[self::identityKey((string) $hub->osm_type, (int) $hub->osm_id)] ?? null;

            if ($lookup === null) {
                $counts['unresolved']++;
                $this->line("unresolved  {$hub->slug}: OpenStreetMap did not answer for its identity, left untouched");

                continue;
            }

            $names = $lookup['names'];
            $missing = array_diff_key($names, $hub->displayNames());

            if ($missing === []) {
                $counts['unchanged']++;
                $this->line('unchanged   '.$hub->slug.': already named as OpenStreetMap has it');

                continue;
            }

            $counts['named']++;
            $counts['languages'] += count($missing);
            $this->line(sprintf('name        %s: %s', $hub->slug, self::describe($missing)));

            if ($dryRun) {
                continue;
            }

            $counts['aliases'] += $registry->fillLocalizedName($hub, $lookup)['aliases'];
        }

        $durationMs = (int) $startedAt->diffInMilliseconds(now());

        Log::info('cityhub.names_filled', $counts + ['dry_run' => $dryRun, 'duration_ms' => $durationMs]);

        $this->info(sprintf(
            '%d hub(s): %d named (%d language(s)), %d already named, %d unresolved; %d alias(es) learned.%s',
            $counts['hubs'],
            $counts['named'],
            $counts['languages'],
            $counts['unchanged'],
            $counts['unresolved'],
            $counts['aliases'],
            $dryRun ? ' Dry run: nothing was written.' : '',
        ));

        return self::SUCCESS;
    }

    /**
     * The hubs this command is for: identified, and without a name in any
     * language — a column never written, or an object in which no entry is a
     * non-empty string (spatie/translatable stores a null or an emptied field
     * as such an entry). A hub with a name in one language was looked up once;
     * a language OpenStreetMap lacks for it stays empty on purpose.
     *
     * @return Collection<int, City>
     */
    private function unnamedHubs(): Collection
    {
        return City::query()
            ->whereNotNull('osm_id')
            ->where(function ($query): void {
                $query->whereNull('display_name')
                    ->orWhereRaw("NOT EXISTS (SELECT 1 FROM jsonb_each_text(display_name) AS entry WHERE coalesce(entry.value, '') <> '')");
            })
            ->orderBy('slug')
            ->get();
    }

    /**
     * Zero counts — a fresh array on every call, because a command instance
     * outlives one run.
     *
     * @return Counts
     */
    private static function noCounts(): array
    {
        return [
            'hubs' => 0,
            'named' => 0,
            'languages' => 0,
            'aliases' => 0,
            'unchanged' => 0,
            'unresolved' => 0,
        ];
    }

    /**
     * Lookups by the identity they answered for. OpenStreetMap answers in no
     * particular order and only for the ids it knows.
     *
     * @param  list<CityLookup>  $lookups
     * @return array<string, CityLookup>
     */
    private static function byIdentity(array $lookups): array
    {
        $byIdentity = [];

        foreach ($lookups as $lookup) {
            $byIdentity[self::identityKey($lookup['osm_type'], $lookup['osm_id'])] = $lookup;
        }

        return $byIdentity;
    }

    /** "R62428" for a relation with that id — the form /lookup speaks. */
    private static function identityKey(string $osmType, int $osmId): string
    {
        return Str::upper(Str::substr($osmType, 0, 1)).$osmId;
    }

    /**
     * @param  array<string, string>  $names
     */
    private static function describe(array $names): string
    {
        $parts = [];

        foreach ($names as $locale => $name) {
            $parts[] = sprintf('%s (%s)', $name, $locale);
        }

        return implode(' · ', $parts);
    }
}
