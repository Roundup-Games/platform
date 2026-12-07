<?php

use App\Support\IconUsage;

// Why this exists (2026-12-07): a dashboard card named its icon "users",
// which is not a Material Symbols icon, and three real icons reached the
// page through arguments nobody had registered. The font only holds the icons
// listed in config/fonts.php, so all four rendered as plain text while
// `php artisan fonts:audit` reported "in sync": it recognised icons by
// pattern-matching the source and never looked at those positions.
//
// IconUsage recognises an icon by WHERE a string sits, never by what it says:
// a span, a component attribute, an array item, a named argument, an argument
// that lands on a parameter called $icon, an assignment, a method that returns
// icons. The fixtures below put ordinary words ("draft", "pending", "home",
// "title") in both kinds of place; only the icon positions may count.

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/icon-usage-'.bin2hex(random_bytes(4));
    mkdir($this->root, 0755, true);
});

afterEach(function () {
    app('files')->deleteDirectory($this->root);
});

function iconUsageWrite(string $path, string $content): void
{
    $full = test()->root.'/'.$path;
    is_dir(dirname($full)) || mkdir(dirname($full), 0755, true);
    file_put_contents($full, $content);
}

function iconUsageFixture(): void
{
    // The catalog of icon names the font family has. "pending", "draft" and
    // "home" are real Material Symbols names too: being a name is not enough.
    iconUsageWrite('catalog.txt', implode("\n", ['group e1a1', 'pending e1a2', 'draft e1a3', 'home e1a4', 'open e1a5',
        'target e1a6', 'person e1a7', 'search e1a8', 'menu e1a9', 'close e1aa', 'edit e1ab', 'star e1ac', 'star_rate e1ad',
        'delete e1ae', 'undo e1af', 'cloud_off e1b0', 'casino e1b1', 'expand_more e1b2', 'mood_bad e1b3', 'edit_off e1b4', 'event_placeholder e1b5', 'edit_note e1b6', 'history_edu e1b7', 'auto_stories e1b8', 'note e1b9', 'ml e1ba', 'request e1bb', 'style e1bc', 'status e1bd'])."\n");

    iconUsageWrite('src/app/Cards.php', <<<'PHP'
        <?php

        namespace Demo;

        enum Kind: string
        {
            case Open = 'open';
            case Shut = 'shut';

            public function icon(): string
            {
                return match ($this) {
                    self::Open => 'target',
                    default => 'menu',
                };
            }
        }

        // Every value is an icon: the enum is a set of icons, whatever method returns them.
        enum Mood: string
        {
            case Glad = 'mood_bad';
            case Calm = 'edit_off';
        }

        // Not every value is an icon: its arms are words, even where a word is also an icon's name.
        enum Health: string
        {
            case Fine = 'search_off';
            case Missed = 'danger';

            public function tone(): string
            {
                return match ($this) {
                    self::Fine => 'search_off',
                    self::Missed => 'danger',
                };
            }
        }

        class Cards
        {
            public ?string $icon = null;

            // A reference to another class's name, as real code has, must not make the scanner lose this class.
            public const MODEL = Kind::class;

            public function community(?object $at): array
            {
                return $this->buildCard('community', 'title', 'desc', 'group', $at);
            }

            public function invented(?object $at): array
            {
                return $this->buildCard('invented', 'title', 'desc', 'users', $at);
            }

            public function words(): array
            {
                return ['title' => 'home', 'status' => 'pending'];
            }

            public function named(): object
            {
                return new Tag(icon: 'person', glyphIcon: 'search', label: 'draft');
            }

            public function assign(): void
            {
                $this->icon = 'menu';
                $tabIcon = 'close';
                $mode = 'draft';
            }

            public function relations(): mixed
            {
                // One of two is an icon's name; that does not make the list a list of icons.
                return $this->loadMissing(['event_placeholder', 'menu']);
            }

            private function buildCard(string $key, string $titleKey, string $descriptionKey, string $icon, ?object $earnedAt): array
            {
                return ['icon' => $icon, 'title' => $titleKey];
            }
        }
        PHP);

    iconUsageWrite('src/views/demo.blade.php', <<<'BLADE'
        <span class="material-symbols-outlined">edit</span>
        <span class="material-symbols-outlined text-sm">{{ $active ? 'star' : 'star_rate' }}</span>
        <span class="material-symbols-outlined">{{ $item->icon }}</span>
        <x-confirm-action :confirmIcon="'undo'" icon="delete" :cancel-icon="'close'" icon-color="draft" label="draft" />
        {{-- Only what an echo inside an icon span can produce counts: not the condition's words. --}}
        <span class="material-symbols-outlined" aria-hidden="true" {{ request()->routeIs('open') ? "style=\"font-variation-settings: 'FILL' 1\"" : '' }}>menu</span>
        <span class="material-symbols-outlined">{{ $row['status'] === 'draft' ? 'edit_note' : 'history_edu' }}</span>
        @php($typeIcons = ['pending' => 'casino', 'open' => 'auto_stories'])
        <span class="material-symbols-outlined">{{ $typeIcons[$game_type ?? 'pending'] ?? 'casino' }}</span>
        BLADE);

    iconUsageWrite('src/js/demo.js', <<<'JS'
        showToast({ icon: 'cloud_off', title: 'draft' });
        el.innerHTML = '<span class="material-symbols-outlined text-5xl">casino</span>';
        const kinds = ['pending', 'draft'];
        const glyphs = ['menu', 'expand_more', 'undo'];
        setTabIcon('edit');
        JS);
}

it('finds the icons the code uses by where each string sits, and nothing else', function () {
    iconUsageFixture();

    $report = (new IconUsage(test()->root.'/catalog.txt'))->scan(test()->root, ['src'], ['menu', 'expand_more']);

    expect($report->names())->toBe([
        'casino', 'close', 'cloud_off', 'delete', 'edit', 'edit_note', 'edit_off', 'expand_more', 'group', 'history_edu', 'menu', 'mood_bad', 'person', 'search', 'star', 'star_rate', 'target', 'undo',
    ]);
});

it('reports an icon that is missing from the list, and an invented name that is no icon at all', function () {
    iconUsageFixture();

    $report = (new IconUsage(test()->root.'/catalog.txt'))->scan(test()->root, ['src'], ['menu', 'expand_more']);

    expect($report->missing)->toHaveKeys(['casino', 'close', 'cloud_off', 'delete', 'edit', 'group', 'person', 'search', 'star', 'star_rate', 'target', 'undo'])
        ->and($report->missing)->not->toHaveKeys(['menu', 'expand_more', 'home', 'pending', 'draft', 'open', 'event_placeholder', 'auto_stories', 'danger'])
        ->and(array_keys($report->invalid))->toBe(['users'])
        ->and($report->invalid['users'])->toHaveCount(1)
        // Located well enough to open the file: source lines for PHP, the file for a template.
        ->and($report->invalid['users'][0])->toStartWith('src/app/Cards.php:')
        ->and($report->missing['undo'])->toContain('src/views/demo.blade.php');
});

it('lists icons registered but used nowhere, for information', function () {
    iconUsageFixture();

    $report = (new IconUsage(test()->root.'/catalog.txt'))->scan(test()->root, ['src'], ['menu', 'expand_more', 'rocket_launch']);

    expect($report->unused)->toBe(['rocket_launch']);
});

it('keeps working without the catalog, on the positions that need no name list', function () {
    iconUsageFixture();

    $report = (new IconUsage(test()->root.'/no-such-catalog.txt'))->scan(test()->root, ['src'], ['menu', 'expand_more']);

    expect($report->validatesNames)->toBeFalse()
        ->and($report->invalid)->toBe([])
        // A method that returns icons can only be told from any other method by the names it returns.
        ->and($report->names())->not->toContain('target', 'mood_bad')
        ->and($report->names())->toContain('group', 'users')
        ->and($report->missing)->toHaveKey('users');
});
