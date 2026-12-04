<?php

use Illuminate\Support\Facades\Schema;

/*
 * Pins the indexes on the three foreign keys that reference a venue (K015):
 * games, campaigns and events name a place through location_id, and the
 * orphan prune, the venue search and every SET NULL delete read that column.
 * A re-squash of the migrations must carry them into the baseline.
 *
 * The migration's down() and up() run for real here, inside the test's
 * transaction (DDL is transactional in Postgres, so the rollback removes
 * what the test built): real DDL on the shared database, which is why this
 * directory is bound to the 'ddl-serial' group in tests/Pest.php and never
 * runs under --parallel.
 */

it('indexes location_id on games, campaigns and events, and the migration is reversible', function (string $table) {
    $indexNames = fn (): array => collect(Schema::getIndexes($table))->pluck('name')->all();

    // The suite's database is migrated up to here: the index is in place.
    expect($indexNames())->toContain("{$table}_location_id_index");

    $migration = require database_path('migrations/2026_12_04_133221_add_location_id_indexes_to_games_campaigns_and_events.php');

    $migration->down();

    $remaining = collect(Schema::getIndexes($table))->pluck('columns')
        ->filter(fn (array $columns): bool => in_array('location_id', $columns, true));

    expect($remaining)->toBeEmpty();

    $migration->up();

    expect($indexNames())->toContain("{$table}_location_id_index");
})->with(['games', 'campaigns', 'events']);
