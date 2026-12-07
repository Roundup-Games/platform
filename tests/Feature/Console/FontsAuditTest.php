<?php

use App\Support\IconUsage;
use Illuminate\Support\Facades\Artisan;

// `php artisan fonts:audit` is the one check standing between an icon and a
// font without it: the font holds only the icons listed in config/fonts.php,
// and an icon used but not listed renders as its name in plain text. Until
// 2026-12-07 the command was advisory, was run by no one automatically, and
// recognised icons by pattern-matching the source — so it reported "in sync"
// while a dashboard card said "users" and three real icons went unregistered.
// It now reads every icon position (IconUsage), fails when an icon would not
// render, and runs with the default test suite.

it('would render every icon the code uses', function () {
    // The command scans the real sources; nothing is seeded or written.
    $exit = Artisan::call('fonts:audit');
    $output = Artisan::output();

    expect($exit)->toBe(0, "The icon audit failed:\n".$output)
        ->and($output)->toContain('Every icon the code uses would render');
});

it('prints the icons the code uses, one per line, for the font build', function () {
    $exit = Artisan::call('fonts:audit', ['--list' => true]);
    $lines = array_values(array_filter(explode("\n", trim(Artisan::output()))));

    expect($exit)->toBe(0)
        ->and($lines)->toContain('close')
        ->and($lines)->toBe(array_values(array_unique($lines)))
        ->and($lines)->each()->toMatch('/^[a-z][a-z0-9_]*$/');

    // Every registered icon is one the code uses, or the font carries dead weight unnoticed.
    $registered = config('fonts.material_symbols');
    expect(array_diff($registered, $lines))->toBe([]);
});

it('ships a font that can render every registered icon', function () {
    // build-tools/subset-icons.sh writes the manifest beside the font after it has
    // verified every ligature; an icon added to the list without a rebuild is in
    // the list but not in the font, and would render as plain text in production.
    $manifest = base_path('resources/fonts/material-symbols-subset.icons.json');
    expect(file_exists($manifest))->toBeTrue('The icon font has no manifest; run: bash build-tools/subset-icons.sh')
        ->and(file_exists(base_path('resources/fonts/material-symbols-subset.woff2')))->toBeTrue();

    $rendered = json_decode((string) file_get_contents($manifest), true)['icons'] ?? [];
    $registered = config('fonts.material_symbols');

    expect(array_diff($registered, $rendered))->toBe([])
        ->and(array_diff($rendered, $registered))->toBe([]);
});
