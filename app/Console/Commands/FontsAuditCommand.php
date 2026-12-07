<?php

namespace App\Console\Commands;

use App\Support\IconUsage;
use App\Support\IconUsageReport;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Does every icon the code uses have a glyph in the font?
 *
 * The font holds only the icons listed in config/fonts.php; an icon used but
 * not listed renders as its name in plain text. The audit finds the icons the
 * code uses by where each string sits (IconUsage), so an icon that reaches
 * the page through an argument or an attribute counts as much as one written
 * in a span, and a name that is no icon at all is reported as that.
 *
 * It fails when an icon would not render, which is what the test suite
 * checks. With --list it prints the icons the code uses, one per line, for
 * build-tools/subset-icons.sh, so that the font is built from exactly what
 * this audit sees. With --fix it adds the missing icons to the list; the
 * font still has to be rebuilt afterwards.
 */
class FontsAuditCommand extends Command
{
    protected $signature = 'fonts:audit
        {--list : Print the icons the code uses, one per line, and nothing else}
        {--fix : Add the icons that are missing to config/fonts.php}';

    protected $description = 'Audit Material Symbols usage: would every icon the code uses render?';

    public function handle(): int
    {
        $registered = config('fonts.material_symbols', []);
        $registered = is_array($registered) ? array_values(array_filter($registered, 'is_string')) : [];

        /** @var IconUsageReport $report */
        $report = (new IconUsage(base_path('build-tools/material-symbols.codepoints')))->scan(base_path(), IconUsage::DIRECTORIES, $registered);

        if ($this->option('list')) {
            foreach ($report->names() as $name) {
                $this->line($name);
            }

            return self::SUCCESS;
        }

        $this->info('Icons registered in config/fonts.php: '.count($registered));
        $this->info('Icons the code uses: '.count($report->names()));

        if (! $report->validatesNames) {
            $this->newLine();
            $this->warn('build-tools/material-symbols.codepoints is not present, so a name that is no icon cannot be told from one, and methods that return icons are not read. Download it to audit fully (see build-tools/subset-icons.sh).');
        }

        if ($report->invalid !== []) {
            $this->newLine();
            $this->error('Used as an icon, but no Material Symbols icon has that name ('.count($report->invalid).'):');

            foreach ($report->invalid as $name => $places) {
                $this->line("  - {$name}  ".implode(', ', array_slice($places, 0, 3)));
            }

            $this->line('  Pick a name from https://fonts.google.com/icons?icon.style=Outlined.');
        }

        $added = [];

        if ($report->missing !== []) {
            $this->newLine();

            if ($this->option('fix') && $this->addMissing(array_keys($report->missing))) {
                $added = array_keys($report->missing);
                $this->info('Added to config/fonts.php ('.count($added).'): '.implode(', ', $added));
            } else {
                $this->warn('Used in code but missing from config/fonts.php ('.count($report->missing).'):');

                foreach ($report->missing as $name => $places) {
                    $this->line("  - {$name}  ".implode(', ', array_slice($places, 0, 3)));
                }

                $this->line('  Add them to config/fonts.php, or run "php artisan fonts:audit --fix".');
            }
        }

        if ($report->unused !== []) {
            $this->newLine();
            $this->comment('Registered but not found in code ('.count($report->unused).') — for information, since a template may choose an icon at run time:');
            $this->line('  '.implode(', ', $report->unused));
        }

        $this->newLine();

        if ($report->invalid === [] && $report->missing === []) {
            $this->info('✓ Every icon the code uses would render.');
        } elseif ($report->invalid === [] && $added !== []) {
            $this->info('The list now has every icon; the font does not yet.');
        } else {
            $this->error(count($report->invalid).' invented name(s), '.(count($report->missing) - count($added)).' icon(s) not registered: some icons would render as text.');
        }

        if ($added !== []) {
            $this->line('Rebuild the font and commit it with its manifest: bash build-tools/subset-icons.sh');
        } elseif ($report->missing !== []) {
            $this->line('After changing the list, rebuild the font: bash build-tools/subset-icons.sh');
        }

        return $report->invalid === [] && count($report->missing) === count($added) ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Append icons to the list in config/fonts.php, under a dated comment.
     *
     * @param  list<string>  $icons
     */
    private function addMissing(array $icons): bool
    {
        $path = base_path('config/fonts.php');
        $content = file_get_contents($path);

        if (! is_string($content)) {
            $this->error("Could not read {$path}.");

            return false;
        }

        $start = strpos($content, "'material_symbols' => [");
        $end = $start === false ? false : strpos($content, "\n    ],\n", $start);

        if ($end === false) {
            $this->error('Could not find the material_symbols list in config/fonts.php; add the icons by hand.');

            return false;
        }

        $lines = [];
        $line = '        ';

        foreach ($icons as $icon) {
            $piece = "'{$icon}', ";

            if (strlen($line.$piece) > 96) {
                $lines[] = rtrim($line);
                $line = '        ';
            }

            $line .= $piece;
        }

        $lines[] = rtrim($line);
        $block = "\n        // ".Carbon::now()->format('Y-m-d')." audit: icons the code uses that were not registered.\n".implode("\n", $lines);

        file_put_contents($path, substr($content, 0, $end).$block.substr($content, $end));

        return true;
    }
}
