<?php

use Illuminate\Support\Facades\Schema;

/*
 * Pins the column that names a city hub in each language (D390) and the
 * trigram index each supported locale gets for the name search's similarity
 * tier (CityRegistryService::searchByName). A re-squash of the migrations
 * must carry them into the baseline.
 *
 * The migration's down() and up() run for real here, inside the test's
 * transaction (DDL is transactional in Postgres, so the rollback removes
 * what the test built): real DDL on the shared database, which is why this
 * directory is bound to the 'ddl-serial' group in tests/Pest.php and never
 * runs under --parallel.
 */

it('adds display_name and a trigram index per supported locale to cities, reversibly', function () {
    // Sorted: the database lists indexes in its own order.
    $indexNames = fn (): array => collect(Schema::getIndexes('cities'))->pluck('name')->sort()->values()->all();
    $nameIndexes = ['cities_display_name_de_trgm_idx', 'cities_display_name_en_trgm_idx'];

    // The suite's database is migrated up to here: column and indexes are in place.
    expect(Schema::hasColumn('cities', 'display_name'))->toBeTrue()
        ->and(collect($indexNames())->intersect($nameIndexes)->values()->all())->toBe($nameIndexes);

    $migration = require database_path('migrations/2026_12_05_205200_add_display_name_to_cities.php');

    $migration->down();

    expect(Schema::hasColumn('cities', 'display_name'))->toBeFalse()
        ->and(collect($indexNames())->intersect($nameIndexes))->toBeEmpty();

    $migration->up();

    expect(Schema::hasColumn('cities', 'display_name'))->toBeTrue()
        ->and(collect($indexNames())->intersect($nameIndexes)->values()->all())->toBe($nameIndexes);
});
