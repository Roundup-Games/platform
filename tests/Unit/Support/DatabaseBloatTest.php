<?php

use App\Support\DatabaseBloat;

//
// DatabaseBloat: which tables hold far more space than their rows need.
// Measured in bytes, because the dead-tuple counter cannot find a table
// that is almost entirely dead — on 2026-12-22 it read 0 for
// user_relationships, 350 MB holding 7 rows — while flagging normal churn
// in scheduled_task_runs, 54 MB holding 154,000.
//
// Fixture rows have the shape the tables() query returns; the sizes are the
// ones production showed that day.
beforeEach(function () {
    $mb = 1048576;

    $this->table = fn (string $name, int $rows, int $megaBytes, int $rowWidth = 100, int $indexes = 4): array => [
        'name' => $name,
        'rows' => $rows,
        'bytes' => $megaBytes * $mb,
        'row_width' => $rowWidth,
        'indexes' => $indexes,
    ];
});

it('reports a table that is almost entirely dead, with the space it wastes', function () {
    $bloated = DatabaseBloat::assess([
        ($this->table)('user_relationships', 7, 350, 71, 4),
    ]);

    expect($bloated)->toHaveCount(1)
        ->and($bloated[0]['name'])->toBe('user_relationships')
        ->and($bloated[0]['waste'])->toBeGreaterThan(349 * 1048576);
});

it('leaves alone a large table whose space is what its rows need', function () {
    expect(DatabaseBloat::assess([
        ($this->table)('scheduled_task_runs', 154_000, 54, 130, 3),
    ]))->toBe([]);
});

it('ignores a small surplus, even where the table is mostly dead', function () {
    expect(DatabaseBloat::assess([
        ($this->table)('campaign_applications', 1, 5),
    ]))->toBe([]);
});

it('ignores a large surplus that is well under half of a big table', function () {
    // A quarter dead in a large table is churn between vacuums, not bloat:
    // the estimate's floor is 20-30% of any healthy table (page fill,
    // alignment padding), so only a surplus that dominates counts.
    expect(DatabaseBloat::assess([
        ($this->table)('event_visits', 1_000_000, 400, 130, 3),
    ]))->toBe([]);
});

it('lists the bloated tables largest first and only those', function () {
    $bloated = DatabaseBloat::assess([
        ($this->table)('game_participants', 21, 98, 191, 5),
        ($this->table)('users', 9, 29, 577, 7),
        ($this->table)('user_relationships', 7, 350, 71, 4),
        ($this->table)('scheduled_task_runs', 154_000, 54, 130, 3),
    ]);

    expect(array_column($bloated, 'name'))->toBe(['user_relationships', 'game_participants', 'users']);
});

it('counts a table the analyser never saw, and expects no less than a page per index', function () {
    $bloated = DatabaseBloat::assess([
        ['name' => 'user_vibe_preferences', 'rows' => 0, 'bytes' => 12 * 1048576, 'row_width' => 0, 'indexes' => 2],
    ]);

    expect($bloated)->toHaveCount(1)
        ->and($bloated[0]['waste'])->toBeGreaterThan(11 * 1048576);
});
