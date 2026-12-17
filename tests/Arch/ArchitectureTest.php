<?php

use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Finder\Finder;

/**
 * Architecture guardrails (adopted from the Traceway Laravel 13 writeup, r/laravel
 * 1xgm9el). Same philosophy as scripts/check_eloquent_practices.sh: high-precision,
 * zero false positives, pinned to zero baseline violations. CI-gating via the Pest
 * suite. When a rule blocks legitimate work, extend the documented ignore list in
 * the same change and leave a comment saying why — never weaken the rule.
 *
 * Performance shape (M073/S03-T03): every rule scans ONLY its target directory.
 * The arch plugin builds — and fully parses — one layer per `toUse()` dependency
 * namespace (a whole-directory scan each), so namespace-wide `not->toUse` rules
 * re-scanned most of app/ plus two vendor trees per rule (~590 files for the enum
 * rule, 747 for the HTTP rule; suite was 11.9s+). Each rule below is expressed as
 * either `toUseNothing()` plus an explicit allowlist (one target-dir scan) or a
 * textual prefilter feeding a small `not->toUse()` suspect list. Failure surfaces
 * are preserved or strictly tightened — see each rule's mapping comment.
 */
arch('value objects are dependency-free')
    ->expect('App\Values')
    ->toUseNothing()
    // The __() translation helper is the only sanctioned global function.
    ->ignoring('__');

/*
 * Mapping (was): `->expect('App\Enums')->not->toUse([Illuminate\Database\Eloquent,
 * Illuminate\Support\Facades, App\Models, App\Services, App\Http, App\Livewire,
 * App\Filament, App\Console])` — eight dependency layers, ~590 file parses.
 * Mapping (now): `toUseNothing()` scans only app/Enums (46 files). Every previous
 * ban still fails: Eloquent and Facades references (any facade class — the old
 * layer membership check and the allowlist strip agree), and all six App
 * namespaces. The rule is strictly stronger: enums may now depend on nothing but
 * their enum siblings and the __() helper. The three grandfathered stragglers
 * (dashboard cache coupling, Discord RSVP/CARD side effects) stay exempt exactly
 * as before — exempt from the whole rule — and must keep their `ignoring` entries,
 * which also strip sibling references to them.
 */
arch('enums stay dependency-light')
    ->expect('App\Enums')
    ->toUseNothing()
    // Sanctioned helpers: the __() translation helper everywhere, and the
    // collect() collection helper (VibeFlag's flag grouping).
    ->ignoring(['__', 'collect'])
    // Pre-existing stragglers: dashboard cache coupling and Discord RSVP side
    // effects. Ignore-listed, not refactored, until they are deliberately moved.
    ->ignoring([
        'App\Enums\DashboardSection',
        'App\Enums\DiscordCardStatus',
        'App\Enums\DiscordRsvpOutcome',
    ]);

/*
 * Mapping (was): `not->toUse([App\Http, App\Livewire, App\Filament, App\Console])`
 * — four dependency layers, ~275 file parses. Mapping (now): `toUseNothing()`
 * scans only app/Dto (33 files) against this allowlist of every dependency shape
 * Dtos legitimately take today (domain models, services, enums, contracts, value
 * primitives like Carbon/Collection). The four presentation/transport bans still
 * fail; anything else new must be added to the allowlist deliberately.
 */
arch('dto shapes stay free of presentation and transport layers')
    ->expect('App\Dto')
    ->toUseNothing()
    ->ignoring([
        'App\Contracts',
        'App\Enums',
        'App\Models',
        'App\Services',
        'Carbon\Carbon',
        'Illuminate\Database\Eloquent\Model',
        'Illuminate\Notifications\DatabaseNotification',
        'Illuminate\Support',
        // Sanctioned global helpers (validation, time, uuid, app helpers).
        '__', 'now', 'collect', 'filled', 'community_now', 'uuid_or_null', 'uuid_array',
    ]);

/*
 * Mapping (was): `not->toUse([App\Http, App\Livewire, App\Filament, App\Console])`
 * on App\Contracts. Mapping (now): `toUseNothing()` scans the single contract
 * file against its legitimate domain dependencies. Same four bans preserved.
 */
arch('contracts stay free of presentation and transport layers')
    ->expect('App\Contracts')
    ->toUseNothing()
    ->ignoring([
        'App\Dto',
        'App\Enums',
        'App\Models',
        'Illuminate\Database\Eloquent\Model',
        'Illuminate\Support\Carbon',
    ]);

/*
 * Mapping (was): `->expect('App')->not->toUse('Illuminate\Support\Facades\Http')`
 * — the App target layer is a 747-file parse. Mapping (now): a textual prefilter
 * picks the suspects and each goes through the identical arch assertion, one
 * class at a time inside one Pest test.
 *
 * Soundness of the prefilter (why the violation surface is identical): a file can
 * only reference the Http facade if the reference is textual — an import
 * (`use Illuminate\Support\Facades\Http;` or a group import), an aliased import,
 * or a fully-qualified usage. Every one of those forms puts BOTH the substrings
 * "Facades" and "Http" in the file, so {contains "Facades"} ∧ {contains "Http"}
 * is a superset of every file the old App-wide arch scan could flag; the arch
 * `not->toUse('Illuminate\Support\Facades\Http')` per suspect remains the
 * semantic check and non-suspects are provably clean.
 *
 * Why one class per expect() call instead of passing the whole array: arch's
 * `not->toUse()` over an ARRAY of targets silently passes when any target is a
 * non-user — inside the plugin, a non-using target throws the positive
 * "Expecting X to use Y" failure, which suppresses the not-negation for the
 * whole expectation. Single-target expectations have the correct semantics
 * (fail iff that class uses the facade), so the loop is per-class.
 */
it('outbound HTTP is confined to client classes', function () {
    $suspects = outboundHttpSuspects();

    expect($suspects)->not->toBeEmpty(
        'Http-facade prefilter found no suspects — the app scan surface changed.'
    );

    foreach ($suspects as $class) {
        expect($class)->not->toUse('Illuminate\Support\Facades\Http');
    }
});

/**
 * Classes under app/ that textually reference the Http facade, minus the
 * sanctioned egress surface — a provable superset of arch's own detection set
 * (see the mapping comment above the rule that consumes this list).
 *
 * @return array<int, class-string>
 */
function outboundHttpSuspects(): array
{
    // Sanctioned egress: dedicated client classes under App\Services\<Provider>
    // and App\SEO. Stragglers below are deliberate exceptions (OAuth callback
    // flow, Cloudflare cache-rules sync) — see .ai/rules/app.md. New outbound
    // calls must go through a client class, never join this list silently.
    $sanctioned = [
        'App\Services',
        'App\SEO',
        'App\Http\Controllers\Auth\OAuthController',
        'App\Console\Commands\SyncCloudflareCacheRules',
    ];

    $suspects = [];

    $files = Finder::create()
        ->files()
        ->in(dirname(__DIR__, 2).'/app')
        ->name('*.php')
        ->sortByName();

    foreach ($files as $file) {
        $source = (string) file_get_contents((string) $file->getRealPath());

        if (! str_contains($source, 'Facades') || ! str_contains($source, 'Http')) {
            continue;
        }

        $class = primaryDeclaredClassName($source);

        if ($class === null) {
            continue;
        }

        foreach ($sanctioned as $prefix) {
            if (str_starts_with($class, $prefix)) {
                continue 2;
            }
        }

        $suspects[] = $class;
    }

    return array_values(array_unique($suspects));
}

/*
 * R093 (M073/S05): test code must not perform real-time waits —
 * elapsed-time behavior is virtualized via Sleep::fake (TestCase wires it
 * suite-wide) / Carbon travel / RateLimiter window shrinking. Native
 * sleep()/usleep()/time_nanosleep()/time_sleep_until() calls grow suite time
 * with wall-clock semantics no assertion needs and bypass Sleep::fake
 * invisibly: of the 2026-11-02 sleeper hypothesis's nine claims, eight were
 * ambient-load noise, but the one real case (PostHog SDK network wait) hid
 * real elapsed time from every profile consumer (see 73-01-CONTEXT.md).
 *
 * Why a tokenizer scan and NOT a layer expectation
 * (`->expect('Tests')->not->toUse('sleep')`): the arch layer only describes
 * class-bearing files — ObjectDescriptionBase::make returns null when a
 * file declares no class/trait/interface/enum — so a layer rule is blind to
 * every Pest-style test file (function-only bodies, exactly where a stray
 * sleep() would land) AND to bootstrap.php alike. A token-level pass over
 * every tests/*.php file is the provable superset: it covers Pest test
 * bodies plus the class-bearing helpers (TestCase, Helpers, Traits,
 * Fixtures), while the single legitimate caller — tests/bootstrap.php's
 * Testcontainers readiness polls, which gate a real Docker PostgreSQL
 * container and cannot be virtualized — is excluded by exact path (the R093
 * carve-out; do not "fix" the bootstrap waits).
 */
it('test code waits only on virtualized time', function () {
    $violations = nativeSleepViolations();

    expect($violations)->toBeEmpty(
        'Native sleep calls in test code — virtualize elapsed time via Sleep::fake()/travel() instead. '
        .'(tests/bootstrap.php Testcontainers readiness polls are the only carve-out.)'
        .($violations === [] ? '' : "\n".implode("\n", $violations))
    );
});

/**
 * Rendered mail is read by its text, never through e().
 *
 * Mail rendered by MailMessage::render() or Mailable::render() has been
 * through the CSS inliner, which writes quotes raw, while e() encodes them:
 * strpos($html, e($text)) misses any copy that carries an apostrophe. Faker
 * puts one in about 1.5% of the names it draws, so such an assertion fails
 * one run in seventy with no change to the code — the nightly of
 * 2026-12-17. Tests\Helpers\RenderedMail reads the mail's words; this keeps
 * the escaped needle out of every test file that renders mail. The same
 * wrong assumption sat in nine of them and stayed green only because their
 * fixtures happened to avoid quotes.
 */
it('a test that renders mail never searches it with e()', function () {
    $violations = escapedNeedlesInMailTests();

    expect($violations)->toBeEmpty(
        'e() against rendered mail: the CSS inliner writes quotes raw, so copy with an apostrophe (1.5% of Faker names) makes the assertion fail at random. '
        .'Read the mail with Tests\\Helpers\\RenderedMail::plainText() or ::decoded() instead.'
        .($violations === [] ? '' : "\n".implode("\n", $violations))
    );
});

/**
 * A negative assertion on a rendered page or component never looks for
 * three characters or fewer.
 *
 * What it searches carries random identifiers: every Livewire component is
 * stamped with an id from str()->random(20), and every page carries a CSRF
 * token. A needle of three letters and digits turns up in one of those ids
 * about once in 13,000 renders, with no change to the code. The nightly of
 * 2026-12-01 stopped on assertDontSee('All') meeting the component id
 * "kg4PlvXOhWdAllJMNdro". Four letters are a million-to-one and are left
 * alone.
 *
 * A needle is judged where it is fixed in the source: a string literal, or
 * a translation key without replacements (read from lang/ as the plain
 * arrays it holds — this suite has no container). Any other needle is a
 * value the scan cannot know, and is not judged.
 */
it('a negative assertion on a rendered page or component never looks for three characters or fewer', function () {
    $violations = shortNegativeNeedlesOnRenderedHtml();

    expect($violations)->toBeEmpty(
        'A needle of three characters or fewer in an assertDontSee*() call: rendered output carries random identifiers '
        .'(a Livewire component id is str()->random(20)), which contain it about once in 13,000 renders. '
        .'Name the element by a longer label or by its markup.'
        .($violations === [] ? '' : "\n".implode("\n", $violations))
    );
});

/**
 * The nightly-group deferral is a three-file lockstep (MEM1615): the files
 * Pest.php binds to the group, the paths CI uses to trigger the group, and
 * the paths pre-push.sh uses. Drift in ONE file is silent — a newly deferred
 * test that no trigger path covers runs only in the nightly cron, and a
 * trigger path for a test that left the group is dead weight that rots.
 *
 * All three sets are re-derived from the real files (never a copied list), so
 * this pins the sources of truth themselves.
 */
it('the nightly test group, its CI trigger paths and its pre-push trigger paths stay in lockstep', function () {
    $ci = deferredTriggerPaths((string) file_get_contents(dirname(__DIR__, 2).'/.github/workflows/ci.yml'));
    $prePush = deferredTriggerPaths((string) file_get_contents(dirname(__DIR__, 2).'/scripts/git/pre-push.sh'));
    $bound = nightlyBoundFiles();

    // Only tests/ paths are group members. The app-side paths in the same
    // trigger set (app/Filament, app/Services/BggClient.php, …) are the
    // "run the group when its production code changes" triggers — by design.
    $triggeredTests = array_values(array_filter($ci, fn (string $path): bool => str_starts_with($path, 'tests/')));

    expect($prePush)->toBe($ci, 'pre-push.sh and ci.yml disagree about which paths trigger the deferred (nightly) test groups.')
        // tests/Pest.php is a trigger path by design (a membership change
        // must run the group at push time) but is obviously not a group member.
        ->and(array_values(array_diff($triggeredTests, [...$bound, 'tests/Pest.php'])))->toBe([], 'tests/ trigger paths that are not bound to the nightly group: dead triggers.')
        ->and(array_values(array_diff($bound, $ci)))->toBe([], 'Nightly-bound files no trigger path covers: editing them runs the group nowhere but the nightly cron.')
        // Every bound file must exist — a renamed test silently drops out of
        // the group AND leaves a dead trigger behind.
        ->and(array_values(array_filter($bound, fn (string $path): bool => ! is_file(dirname(__DIR__, 2).'/'.$path))))->toBe([], 'Nightly-bound files that do not exist.');
});

/*
 * A parallel run leaves its PostgreSQL container behind by design — no
 * worker can stop a shared container — and the next run's primary removes it
 * once no process of that run is alive. The postgres image keeps its data in
 * an anonymous volume, and `docker rm -f` leaves that volume where it is: a
 * migrated, seeded database of about 100 MB per run that nothing ever removes.
 * On 2026-12-13 one machine's Docker disk was full with 733 of them (79 GB),
 * and a push's gate failed on "Disk full" inside an unrelated test.
 */
it('the test bootstrap removes a stale container together with its volume', function () {
    $bootstrap = (string) file_get_contents(dirname(__DIR__).'/bootstrap.php');

    preg_match_all('/docker %s rm (?<flags>(?:-[a-z]+\s+)+)%s/', $bootstrap, $removals);

    // Negative-result control: a bootstrap that no longer removed containers
    // by hand would otherwise pass on an empty set.
    expect($removals['flags'])->not->toBeEmpty();

    foreach ($removals['flags'] as $flags) {
        expect(str_contains(str_replace(' ', '', $flags), 'v'))->toBeTrue(
            "`docker rm {$flags}` leaves the container's anonymous volume behind.",
        );
    }
});

/**
 * The lockstep above pins WHICH files the two deferred groups cover. These
 * two pin whether the default path — the --parallel run CI and pre-push make
 * on every push — actually skips them. Until M085/S04 it skipped neither,
 * silently, for two independent reasons:
 *
 *  - Flag form. Under --parallel a comma list in ONE --exclude-group flag
 *    excludes nothing (--exclude-group=ddl-serial,nightly ran the whole
 *    suite), although the serial runner accepts it. Only the flag repeated
 *    once per group works.
 *  - Reachability. The file-level uses()->group()->in() binding in Pest.php
 *    covers files that register Pest tests as they load. It never reaches a
 *    traditional PHPUnit-style class: that needs PHPUnit's own
 *    #[Group('nightly')] (19 GameSystemRequestServiceBggSyncTest cases ran
 *    on every default-path run).
 *
 * Both are read off the real files, like the lockstep.
 */
it('the default test path excludes ddl-serial and nightly with one flag per group, in CI and in pre-push', function () {
    $violations = [];

    foreach (['.github/workflows/ci.yml', 'scripts/git/pre-push.sh'] as $path) {
        $source = (string) file_get_contents(dirname(__DIR__, 2).'/'.$path);
        $defaultPathRuns = 0;

        foreach (nonCommentCommands($source) as $line => $command) {
            $excluded = excludeGroupValues($command);

            foreach ($excluded as $value) {
                if (str_contains($value, ',')) {
                    $violations[] = "{$path}:{$line}: --exclude-group={$value} names several groups — under --parallel a comma list excludes nothing. Pass --exclude-group once per group.";
                }
            }

            if (! isDefaultPathTestRun($command)) {
                continue;
            }

            $defaultPathRuns++;

            foreach (['ddl-serial', 'nightly'] as $group) {
                if (! in_array($group, $excluded, true)) {
                    $violations[] = "{$path}:{$line}: the default-path --parallel run does not exclude '{$group}' (excluded: ".($excluded === [] ? 'nothing' : implode(', ', $excluded)).').';
                }
            }
        }

        // Negative-result control: a reader that no longer recognises the
        // default path would otherwise pass on an empty set.
        if ($defaultPathRuns === 0) {
            $violations[] = "{$path}: no default-path --parallel test run found — the reader no longer recognises the command.";
        }
    }

    expect($violations)->toBe([], 'The default test path must leave out the ddl-serial and nightly groups, one --exclude-group flag each.'
        .($violations === [] ? '' : "\n".implode("\n", $violations)));
});

it('every nightly-bound file is reachable through the nightly group', function () {
    $unreachable = [];

    foreach (nightlyBoundFiles() as $path) {
        $source = (string) file_get_contents(dirname(__DIR__, 2).'/'.$path);

        if (registersPestTestsOnLoad($source) || declaredClassCarriesGroup($source, 'nightly')) {
            continue;
        }

        $unreachable[] = $path;
    }

    expect($unreachable)->toBe([], 'Nightly-bound files that --group=nightly cannot reach: the uses()->group()->in() binding covers only files that register '
        .'Pest tests as they load; a traditional PHPUnit-style class needs PHPUnit\'s own #[Group(\'nightly\')] on the class.'
        .($unreachable === [] ? '' : "\n".implode("\n", $unreachable)));
});

it('every test file begins with a PHP open tag, so the runner registers its tests', function () {
    $printedAsText = [];

    foreach (Finder::create()->in(dirname(__DIR__))->name('*.php')->files() as $file) {
        // Only the head is tokenized: the first token is all that is judged.
        $tokens = token_get_all(substr((string) file_get_contents($file->getPathname()), 0, 512));
        $index = 0;

        // A byte-order mark or whitespace before the tag is printed, but costs no tests.
        while (isset($tokens[$index]) && is_array($tokens[$index]) && $tokens[$index][0] === T_INLINE_HTML && trim($tokens[$index][1], "\xEF\xBB\xBF \t\n\r") === '') {
            $index++;
        }

        if (! isset($tokens[$index]) || ! is_array($tokens[$index]) || $tokens[$index][0] !== T_OPEN_TAG) {
            $printedAsText[] = $file->getRelativePathname();
        }
    }

    expect($printedAsText)->toBe([], 'Test files that do not begin with a PHP open tag are printed as text and register no tests. The runner '
        .'still exits 0, so the file counts as green while none of its tests ran. A usual cause is "<?php>" in place of "<?php". '
        .($printedAsText === [] ? '' : "\n".implode("\n", $printedAsText)));
});

it('every view that loads the app bundle gives Livewire its script config first', function () {
    $withoutConfig = [];

    foreach (Finder::create()->in(dirname(__DIR__, 2).'/resources/views')->name('*.blade.php')->files() as $file) {
        $source = (string) file_get_contents($file->getPathname());

        // Only the bundle matters: a stylesheet on its own loads no Livewire.
        if (preg_match('/@vite\([^)]*resources\/js\/app\.js/', $source, $bundle) !== 1) {
            continue;
        }

        $config = strpos($source, '@livewireScriptConfig');

        if ($config === false || $config > strpos($source, $bundle[0])) {
            $withoutConfig[] = $file->getRelativePathname();
        }
    }

    expect($withoutConfig)->toBe([], 'Views that load resources/js/app.js with no @livewireScriptConfig before it: the Livewire bundled in app.js '
        .'starts itself on DOMContentLoaded when a page gives it no config, and app.js starts it as well; the second start registers its Alpine '
        .'plugins again, and the second registration of $persist throws on every load of the page (the sign-in page until 2026-12-08).'
        .($withoutConfig === [] ? '' : "\n".implode("\n", $withoutConfig)));
});

/**
 * The repo-relative paths whose change triggers the deferred test groups —
 * parsed from either lockstep source. ci.yml carries them on one `git diff
 * --name-only BASE..HEAD -- a b c` line; pre-push.sh in a `deferred_paths=(…)`
 * array with shell comments. Sorted, de-duplicated.
 *
 * @return list<string>
 */
function deferredTriggerPaths(string $source): array
{
    if (preg_match('/deferred_paths=\((.*?)^\)/ms', $source, $m) === 1) {
        $body = preg_replace('/^\s*#.*$/m', '', (string) $m[1]);

        $paths = preg_split('/\s+/', trim((string) $body)) ?: [];
    } else {
        // ci.yml: the count behind the deferred=changed probe. The path
        // list runs from the "--" separator to the first pipe.
        if (preg_match('/^\s*deferred=\$\(git diff --name-only "\$BASE"\.\.HEAD -- (.+?) \|/m', $source, $m) !== 1) {
            return [];
        }

        $paths = preg_split('/\s+/', trim((string) $m[1])) ?: [];
    }

    $paths = array_values(array_filter($paths, fn (string $path): bool => $path !== ''));
    sort($paths);

    return array_values(array_unique($paths));
}

/**
 * Files Pest.php binds to the 'nightly' group, as repo-relative paths
 * (Pest.php targets are relative to tests/).
 *
 * @return list<string>
 */
function nightlyBoundFiles(): array
{
    $source = (string) file_get_contents(dirname(__DIR__).'/Pest.php');

    if (preg_match("/uses\(\)->group\('nightly'\)->in\((.*?)^\);/ms", $source, $m) !== 1) {
        return [];
    }

    preg_match_all("/'([^']+)'/", (string) $m[1], $quotes);

    $files = array_map(fn (string $target): string => 'tests/'.ltrim($target, '/'), $quotes[1]);
    sort($files);

    return $files;
}

/**
 * The logical commands of a workflow or hook script — comment and blank
 * lines dropped, backslash continuations joined — keyed by the 1-based line
 * number each command starts on.
 *
 * @return array<int, string>
 */
function nonCommentCommands(string $source): array
{
    $commands = [];
    $start = null;
    $text = '';

    foreach (explode("\n", $source) as $index => $line) {
        $line = trim($line);

        if ($start === null && ($line === '' || str_starts_with($line, '#'))) {
            continue;
        }

        $start ??= $index + 1;

        if (str_ends_with($line, '\\')) {
            $text .= substr($line, 0, -1).' ';

            continue;
        }

        $commands[$start] = trim($text.$line);
        $start = null;
        $text = '';
    }

    return $commands;
}

/**
 * The group names every --exclude-group flag on a test-runner command
 * carries, in order — the `=value` and the ` value` spellings both.
 *
 * @return array<int, string>
 */
function excludeGroupValues(string $command): array
{
    preg_match_all('/--exclude-group(?:=|\s+)("[^"\s]+"|\'[^\'\s]+\'|[^\s\'"\\\\;|&<>]+)/', $command, $matches);

    return array_map(fn (string $value): string => trim($value, '"\''), $matches[1]);
}

/**
 * Whether a command is the default test path: a test runner distributing
 * over --parallel workers without being scoped to one --group — the whole
 * suite, minus whatever it excludes.
 */
function isDefaultPathTestRun(string $command): bool
{
    return str_contains($command, '--parallel')
        && (str_contains($command, 'pest ') || str_contains($command, 'artisan test'))
        && preg_match('/(?<![\w-])--group(?:=|\s)/', $command) !== 1;
}

/**
 * Whether the source registers Pest tests as it is loaded: a call to
 * it(/test(/describe( outside every class-like body — a describe() closure
 * runs at load time too, so its indented it() calls count through it. A
 * traditional PHPUnit-style class keeps everything inside its body and
 * never matches. Tokenizer pass: comments and strings yield no call tokens.
 */
function registersPestTestsOnLoad(string $source): bool
{
    /** @var array<int, array{0: int, 1: string, 2: int}|string> $tokens */
    $tokens = token_get_all($source);
    $count = count($tokens);
    // One entry per open brace: true while it opens a class-like body.
    $openBraces = [];
    $classPending = false;

    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];

        if (is_array($token) && in_array($token[0], [T_CLASS, T_ENUM, T_INTERFACE, T_TRAIT], true)) {
            // `Foo::class` is a keyword constant, not a declaration.
            $before = significantTokenBefore($tokens, $i);
            $classPending = ! (is_array($before) && $before[0] === T_DOUBLE_COLON);

            continue;
        }

        if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
            $openBraces[] = $classPending;
            $classPending = false;

            continue;
        }

        if ($token === '}') {
            array_pop($openBraces);

            continue;
        }

        $callee = null;

        if (is_array($token) && in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
            // By its last segment, so `it`, `\it` and `Pest\it` all count.
            $callee = strtolower(substr((string) strrchr('\\'.$token[1], '\\'), 1));
        }

        if (in_array(true, $openBraces, true) || $callee === null || ! in_array($callee, ['it', 'test', 'describe'], true)) {
            continue;
        }

        // Called as a plain function: the next significant token is "(", and
        // it is no member ($x->it()), static (X::it()) or declaration form.
        $before = significantTokenBefore($tokens, $i);
        $isPlainCall = significantTokenAfter($tokens, $i) === '('
            && ! (is_array($before) && in_array($before[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_FN, T_NEW], true));

        if ($isPlainCall) {
            return true;
        }
    }

    return false;
}

/**
 * The nearest token before $index that is neither whitespace nor a comment:
 * a tokenizer array token, a single-character string, or null.
 *
 * @param  array<int, array{0: int, 1: string, 2: int}|string>  $tokens
 * @return array{0: int, 1: string, 2: int}|string|null
 */
function significantTokenBefore(array $tokens, int $index): array|string|null
{
    for ($i = $index - 1; $i >= 0; $i--) {
        if (! is_array($tokens[$i]) || ! in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            return $tokens[$i];
        }
    }

    return null;
}

/**
 * The nearest token after $index that is neither whitespace nor a comment.
 *
 * @param  array<int, array{0: int, 1: string, 2: int}|string>  $tokens
 * @return array{0: int, 1: string, 2: int}|string|null
 */
function significantTokenAfter(array $tokens, int $index): array|string|null
{
    $count = count($tokens);

    for ($i = $index + 1; $i < $count; $i++) {
        if (! is_array($tokens[$i]) || ! in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            return $tokens[$i];
        }
    }

    return null;
}

/**
 * Whether the first class-like declaration in the source carries PHPUnit's
 * #[Group('<group>')] attribute — read through reflection, the way PHPUnit
 * itself reads it, so the imported and the fully-qualified spelling both
 * count and a look-alike in a comment does not.
 */
function declaredClassCarriesGroup(string $source, string $group): bool
{
    $className = primaryDeclaredClassName($source);

    if ($className === null || ! class_exists($className)) {
        return false;
    }

    foreach ((new ReflectionClass($className))->getAttributes(Group::class) as $attribute) {
        if (in_array($group, $attribute->getArguments(), true)) {
            return true;
        }
    }

    return false;
}

/**
 * Direct calls to native sleep functions in test code under tests/, as
 * `relative/path.php:line` entries — a tokenizer pass over every tests/*.php
 * file except tests/bootstrap.php (R093 carve-out). A textual prefilter keeps
 * the tokenizer off the files that never mention sleep at all.
 *
 * @return array<int, string>
 */
function nativeSleepViolations(): array
{
    $banned = ['sleep', 'usleep', 'time_nanosleep', 'time_sleep_until'];

    $violations = [];

    $files = Finder::create()
        ->files()
        ->in(dirname(__DIR__))
        ->name('*.php')
        ->sortByName();

    foreach ($files as $file) {
        // R093 carve-out: the three usleep(500_000) Testcontainers readiness
        // polls in bootstrap.php wait for a real external container to accept
        // connections — harness boot code, not test-body elapsed-time behavior.
        // Compared as the Finder-relative pathname, not getRealPath(), so a
        // symlinked checkout (worktrees) cannot break the match.
        if ($file->getRelativePathname() === 'bootstrap.php') {
            continue;
        }

        $source = (string) file_get_contents((string) $file->getRealPath());

        // Every banned function name contains "sleep" — one case-insensitive
        // prefilter covers all four (and docblock mentions just trigger a scan).
        if (! str_contains(strtolower($source), 'sleep')) {
            continue;
        }

        $violations = [...$violations, ...array_map(
            fn (int $line): string => $file->getRelativePathname().':'.$line,
            globalFunctionCallLines($source, $banned)
        )];
    }

    return $violations;
}

/**
 * "file:line" for every direct call to e() in a test file that renders
 * mail. What makes a file one that renders mail is the one thing the scan
 * cannot infer, so it is stated narrowly: a toMail() call, a mail class,
 * a captured HTML body. The single exemption is the test that states the
 * defect itself (RenderedMailTest proves that e() misses a quote).
 *
 * Tokenizer-only through globalFunctionCallLines(): comments and strings
 * never count, so a docblock may say e() as often as it needs to.
 *
 * @return array<int, string>
 */
function escapedNeedlesInMailTests(): array
{
    // Literal markers, not a regular expression: a pattern that fails to
    // compile reads as "no match", and the rule would pass while checking
    // nothing.
    $rendersMail = ['->toMail(', 'MailMessage', 'Mailable', 'use App\\Mail\\', '->getHtmlBody('];
    $statesTheDefect = 'Email/RenderedMailTest.php';

    $violations = [];

    $files = Finder::create()
        ->files()
        ->in(dirname(__DIR__).'/Feature')
        ->name('*Test.php')
        ->sortByName();

    foreach ($files as $file) {
        if ($file->getRelativePathname() === $statesTheDefect) {
            continue;
        }

        $source = (string) file_get_contents((string) $file->getRealPath());

        foreach ($rendersMail as $marker) {
            if (str_contains($source, $marker)) {
                $violations = [...$violations, ...array_map(
                    fn (int $line): string => $file->getRelativePathname().':'.$line,
                    globalFunctionCallLines($source, ['e'])
                )];

                break;
            }
        }
    }

    return $violations;
}

/**
 * "file:line  needle" for every assertDontSee*() call in the tests whose
 * needle is fixed in the source, three characters or fewer, and made of
 * letters and digits — the shape a random identifier can contain.
 *
 * Tokenizer-only: comments and strings never yield the call's name, so a
 * comment that quotes an offending line is not an offence.
 *
 * @return array<int, string>
 */
function shortNegativeNeedlesOnRenderedHtml(): array
{
    $violations = [];

    $files = Finder::create()
        ->files()
        ->in(dirname(__DIR__))
        ->name('*.php')
        ->sortByName();

    foreach ($files as $file) {
        if ($file->getRelativePathname() === 'Arch/ArchitectureTest.php') {
            continue;
        }

        $source = (string) file_get_contents((string) $file->getRealPath());
        /** @var array<int, array{0: int, 1: string, 2: int}|string> $tokens */
        $tokens = token_get_all($source);
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if (! is_array($token) || $token[0] !== T_STRING || ! str_starts_with($token[1], 'assertDontSee')) {
                continue;
            }

            $argument = firstArgumentText($tokens, $i);

            foreach (fixedNeedleValues($argument) as $needle) {
                if (mb_strlen($needle) <= 3 && preg_match('/^[A-Za-z0-9+\/=]+$/', $needle) === 1) {
                    $violations[] = $file->getRelativePathname().':'.$token[2].'  '.json_encode($needle);
                }
            }
        }
    }

    return $violations;
}

/**
 * The text of the first argument of the call whose name token is at $index,
 * or an empty string when there is none. Whitespace and comments inside the
 * argument are dropped, so the result parses with plain patterns.
 *
 * @param  array<int, array{0: int, 1: string, 2: int}|string>  $tokens
 */
function firstArgumentText(array $tokens, int $index): string
{
    $count = count($tokens);
    $depth = 0;
    $text = '';
    $opened = false;

    for ($i = $index + 1; $i < $count; $i++) {
        $token = $tokens[$i];

        if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }

        $piece = is_array($token) ? $token[1] : $token;

        if (! $opened) {
            if ($piece !== '(') {
                return '';
            }

            $opened = true;

            continue;
        }

        if ($depth === 0 && ($piece === ',' || $piece === ')')) {
            break;
        }

        if (in_array($piece, ['(', '[', '{'], true)) {
            $depth++;
        }

        if (in_array($piece, [')', ']', '}'], true)) {
            $depth--;
        }

        $text .= $piece;
    }

    return $opened ? $text : '';
}

/**
 * The values a needle expression is fixed to: a string literal's value, a
 * translation key's values in lang/en and lang/de (when the call passes no
 * replacements), and the same for each element of an array literal. An
 * expression whose value lives in a variable or a function answers nothing.
 *
 * @return array<int, string>
 */
function fixedNeedleValues(string $expression): array
{
    $expression = trim($expression);

    if ($expression === '') {
        return [];
    }

    if ($expression[0] === '[') {
        return array_merge(...array_map('fixedNeedleValues', splitTopLevel(substr($expression, 1, -1))));
    }

    if (str_starts_with($expression, '__(') || str_starts_with($expression, 'trans(')) {
        // __('key'), __('key', 'de') and __('key', [], 'en') all name fixed
        // copy. Replacements that carry values decide the length at run time.
        $head = str_starts_with($expression, '__(') ? 3 : 6;
        $parts = splitTopLevel(substr($expression, $head, -1));
        $key = stringValue(trim($parts[0] ?? ''));

        if ($key === null || count($parts) > 3) {
            return [];
        }

        $second = trim($parts[1] ?? '[]');

        if (! in_array($second, ['[]', "'en'", "'de'", '"en"', '"de"'], true)) {
            return [];
        }

        $values = array_filter(
            translationValuesFromLangFiles($key),
            fn ($value): bool => is_string($value) && $value !== ''
        );

        return array_values($values);
    }

    if ($expression[0] === "'" || $expression[0] === '"') {
        $value = stringValue($expression);

        return $value === null ? [] : [$value];
    }

    return [];
}

/**
 * The value of a string literal, or null when it is interpolated.
 */
function stringValue(string $literal): ?string
{
    if (strlen($literal) < 2 || ! str_ends_with($literal, $literal[0])) {
        return null;
    }

    $body = substr($literal, 1, -1);

    if ($literal[0] === "'") {
        return str_replace(['\\\\', "\\'"], ['\\', "'"], $body);
    }

    // A double-quoted literal with a variable in it is not a fixed value.
    if (str_contains($body, '$')) {
        return null;
    }

    return str_replace(['\\"', '\\\\', '\n', '\t'], ['"', '\\', "\n", "\t"], $body);
}

/**
 * Split a comma-separated list at its top level.
 *
 * @return array<int, string>
 */
function splitTopLevel(string $list): array
{
    $parts = [];
    $depth = 0;
    $current = '';

    for ($i = 0; $i < strlen($list); $i++) {
        $ch = $list[$i];

        if ($ch === "'" || $ch === '"') {
            $quote = $ch;
            $current .= $ch;

            while (++$i < strlen($list)) {
                $current .= $list[$i];

                if ($list[$i] === '\\') {
                    $current .= $list[++$i] ?? '';
                } elseif ($list[$i] === $quote) {
                    break;
                }
            }

            continue;
        }

        if (in_array($ch, ['(', '[', '{'], true)) {
            $depth++;
        }

        if (in_array($ch, [')', ']', '}'], true)) {
            $depth--;
        }

        if ($ch === ',' && $depth === 0) {
            $parts[] = $current;
            $current = '';

            continue;
        }

        $current .= $ch;
    }

    if (trim($current) !== '') {
        $parts[] = $current;
    }

    return $parts;
}

/**
 * A translation key's values in lang/en and lang/de, read from the files
 * as the plain arrays they are.
 *
 * @return array<int, mixed>
 */
function translationValuesFromLangFiles(string $key): array
{
    $domain = strstr($key, '.', true);

    if ($domain === false) {
        return [];
    }

    $values = [];

    foreach (['en', 'de'] as $locale) {
        $file = dirname(__DIR__, 2).'/lang/'.$locale.'/'.$domain.'.php';

        if (! is_file($file)) {
            continue;
        }

        try {
            /** @var mixed $lines */
            $lines = include $file;
        } catch (Throwable) {
            continue;
        }

        if (is_array($lines)) {
            $values[] = Arr::get($lines, substr($key, strlen($domain) + 1));
        }
    }

    return $values;
}

/**
 * Line numbers of direct calls to the given (lowercase) global functions in
 * the source: a T_STRING name followed by "(", excluding
 * method ($x->sleep()), nullsafe ($x?->sleep()), static (X::sleep()) and
 * declaration (function sleep()) forms — those never reach the global
 * functions. Tokenizer-only: no parse, no reflection.
 *
 * @param  array<int, string>  $banned
 * @return array<int, int>
 */
function globalFunctionCallLines(string $source, array $banned): array
{
    /** @var array<int, array{0: int, 1: string, 2: int}|string> $tokens */
    $tokens = token_get_all($source);
    $count = count($tokens);
    $lines = [];

    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];

        // Unqualified call names arrive as T_STRING; fully-qualified ones
        // ("\\sleep()") as single-segment T_NAME_FULLY_QUALIFIED. Qualified
        // multi-segment names ("Foo\\sleep()") can never resolve to the
        // global function and stay out of scope, as do comments and strings
        // — the tokenizer only yields these tokens for actual code.
        $callee = null;

        if (is_array($token) && $token[0] === T_STRING) {
            $callee = strtolower($token[1]);
        } elseif (is_array($token) && $token[0] === T_NAME_FULLY_QUALIFIED && ! str_contains(substr($token[1], 1), '\\')) {
            $callee = strtolower(substr($token[1], 1));
        }

        if ($callee === null || ! in_array($callee, $banned, true)) {
            continue;
        }

        // The name must be called: the next significant token is "(".
        $isCall = false;

        for ($j = $i + 1; $j < $count; $j++) {
            $next = $tokens[$j];

            if (is_array($next) && in_array($next[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $isCall = $next === '(';

            break;
        }

        if (! $isCall) {
            continue;
        }

        // ...but not as a member of another construct: method ($x->sleep()),
        // nullsafe ($x?->sleep()), static (X::sleep(), static::sleep()) calls
        // and declarations/new-expressions — none reach the global function.
        // The operators are array tokens (T_OBJECT_OPERATOR et al.), never
        // bare strings.
        for ($j = $i - 1; $j >= 0; $j--) {
            $previous = $tokens[$j];

            if (is_array($previous) && in_array($previous[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $notAGlobalCall = is_array($previous)
                && in_array($previous[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_FN, T_NEW], true);

            if ($notAGlobalCall) {
                continue 2;
            }

            break;
        }

        $lines[] = $token[2];
    }

    return $lines;
}

/**
 * The first named class-like declaration (class, enum, interface, trait) in the
 * given source, fully qualified — a tokenizer pass with no parse or reflection,
 * mirroring how the arch plugin derives layer names from each file.
 */
function primaryDeclaredClassName(string $source): ?string
{
    $namespace = '';
    /** @var array<int, array{0: int, 1: string, 2: int}|string $tokens */
    $tokens = token_get_all($source);
    $count = count($tokens);

    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];

        if (! is_array($token)) {
            continue;
        }

        if ($token[0] === T_NAMESPACE) {
            for ($j = $i + 1; $j < $count; $j++) {
                $next = $tokens[$j];

                if (is_array($next) && in_array($next[0], [T_STRING, T_NAME_QUALIFIED], true)) {
                    $namespace = ltrim($next[1], '\\');

                    break;
                }

                if (is_array($next) && in_array($next[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }

                break; // `namespace {` (braced global namespace) or malformed.
            }

            continue;
        }

        if (! in_array($token[0], [T_CLASS, T_ENUM, T_INTERFACE, T_TRAIT], true)) {
            continue;
        }

        // Skip `Foo::class` constants — the previous significant token is `::`.
        for ($j = $i - 1; $j >= 0; $j--) {
            $previous = $tokens[$j];

            if (is_array($previous) && in_array($previous[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            if (is_string($previous) && $previous === '::') {
                continue 2;
            }

            break;
        }

        // The declared name is the next T_STRING; anonymous classes hit
        // something else first (`(`, `{`, T_EXTENDS, ...) and are skipped.
        for ($j = $i + 1; $j < $count; $j++) {
            $next = $tokens[$j];

            if (is_array($next) && $next[0] === T_STRING) {
                return $namespace === '' ? $next[1] : $namespace.'\\'.$next[1];
            }

            if (is_array($next) && in_array($next[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            break;
        }
    }

    return null;
}
