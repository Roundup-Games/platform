<?php

namespace App\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Finds the Material Symbols icons the code uses — by where a string sits,
 * never by what it says.
 *
 * The icon font holds only the icons listed in config/fonts.php, so an icon
 * that is used but not listed renders as its name in plain text. Telling
 * those apart by pattern-matching the source missed every icon that reached
 * the page through an argument, and could not report a name that is no icon
 * at all (a dashboard card said "users"). So a string is an icon when it sits
 * where an icon goes:
 *
 *  - in an icon span: <span class="material-symbols-outlined">close</span>,
 *    also inside a Blade echo in that span and inside a script's markup;
 *  - under a name that says icon: an array item or component attribute
 *    ('icon' => …, 'confirmIcon' => …, :cancel-icon="'close'"), a named
 *    argument (icon: …), a variable or property ($tabIcon = …, ->icon = …);
 *  - as an argument that lands on a parameter whose name says icon
 *    (buildCard('key', 'title', 'text', 'group', …) — IconSignatures);
 *  - as a property or call in a script (showToast({ icon: … }), setTabIcon(…));
 *  - in a list whose other items are icons (['menu', 'expand_more', 'undo']).
 *
 * With the font family's catalog of names two more follow, since without it
 * any string could be mistaken for one: a method whose name says icon may
 * return only icons, and so may the match arms of an enum (their values are
 * rendered as icons through the enum).
 *
 * Sources are read one at a time and walked on PHP's own tokens, so the scan
 * fits in the memory PHP gives a command by default.
 */
final class IconUsage
{
    /** A name that names an icon: "icon" itself, or one ending in it (confirmIcon, cancel-icon, glyph_icon). iconColor and icon_size describe an icon; they do not name one. */
    private const NAMES_AN_ICON = '/icon$/i';

    /** Describes an icon rather than holding or returning one: iconColor, icon_size, iconUrl. */
    public const DESCRIBES_AN_ICON = '/icon_?(?:color|colour|size|position|width|height|class|style|variant|url|path|label|alt|title)/i';

    /** Holds or returns an icon: any identifier with "icon" in it, unless it only describes one. Used for methods and parameters, whose names say more than "icon" ($entityIcon, getNavigationIcon). */
    public const HOLDS_AN_ICON = '/icon/i';

    /** Where the sources that can hold icons live, relative to the project's base path. */
    public const DIRECTORIES = ['app', 'config', 'routes', 'resources/views', 'resources/js'];

    /** An icon name: lower-case letters, digits and underscores. */
    private const NAME = '/^[a-z][a-z0-9]*(?:_[a-z0-9]+)*$/';

    /** An icon span's text, with nothing dynamic in it. */
    private const SPAN = '/material-symbols-outlined\b[^>]*>\s*([a-z][a-z0-9]*(?:_[a-z0-9]+)*)\s*</s';

    /** An icon span, up to its closing tag, whatever it holds — as long as it holds no other element. */
    private const SPAN_BLOCK = '/material-symbols-outlined\b[^>]*>([^<]*)<\/span>/s';

    /** A Blade echo. */
    private const ECHO = '/\{\{(.*?)\}\}/s';

    /** An echo that is one quoted name and nothing else. */
    private const ECHOED_ONLY = '/^(?:[a-z_\][()$>\-!]+\s*)?([\'"])([a-z][a-z0-9]*(?:_[a-z0-9]+)*)\1$/';

    private const QUOTED_NAME = '/([\'"])([a-z][a-z0-9]*(?:_[a-z0-9]+)*)\1/';

    /** A script's object property under a name that says icon: icon: 'cloud_off', confirmIcon: "undo". */
    private const SCRIPT_PROPERTY = '/\b[A-Za-z_$]*[iI]con[A-Za-z0-9_$]*\s*:\s*([\'"])([a-z][a-z0-9]*(?:_[a-z0-9]+)*)\1/';

    /** A script's call of a function whose name says icon: setTabIcon('edit'). */
    private const SCRIPT_CALL = '/\b[A-Za-z_$]*[iI]con[A-Za-z0-9_$]*\s*\(\s*([\'"])([a-z][a-z0-9]*(?:_[a-z0-9]+)*)\1/';

    /** A script's array literal on one line. */
    private const SCRIPT_LIST = '/\[([^\[\]\n]*)\]/';

    /** A token that is neither whitespace nor a comment. */
    private const SKIPPED = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];

    /** @var array<string, true> every icon name the font family has; empty without the catalog */
    private array $catalog = [];

    public function __construct(private readonly string $catalogPath) {}

    /**
     * @param  list<string>  $directories  where to look, relative to the base path
     * @param  list<string>  $known  the icons already registered
     */
    public function scan(string $basePath, array $directories, array $known): IconUsageReport
    {
        $basePath = rtrim($basePath, '/');
        $this->catalog = $this->readCatalog();
        $knownSet = array_fill_keys($known, true);

        $php = $templates = $scripts = [];

        foreach ($directories as $directory) {
            $root = $basePath.'/'.$directory;

            if (! is_dir($root)) {
                continue;
            }

            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

            foreach ($files as $file) {
                if (! ($file instanceof SplFileInfo) || ! $file->isFile()) {
                    continue;
                }

                $name = $file->getFilename();
                $relative = $directory.'/'.str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));

                if (str_ends_with($name, '.blade.php')) {
                    $templates[] = $relative;
                } elseif (str_ends_with($name, '.php')) {
                    $php[] = $relative;
                } elseif (preg_match('/\.(?:js|ts|jsx|tsx|vue)$/', $name) === 1) {
                    $scripts[] = $relative;
                }
            }
        }

        /** @var array<string, array<string, true>> $found icon name => where it was found */
        $found = [];

        $record = function (string $name, string $where) use (&$found): void {
            $found[$name][$where] = true;
        };

        $sourceOf = function (string $relative) use ($basePath): string {
            $source = file_get_contents($basePath.'/'.$relative);

            return is_string($source) ? $source : '';
        };

        // What a function takes, so that an argument can be matched to its parameter.
        $signatures = new IconSignatures;

        foreach ($php as $relative) {
            $signatures->index(token_get_all($sourceOf($relative)));
        }

        if ($this->catalog !== []) {
            // An enum whose every value is an icon's name is a set of icons, whichever way it is rendered.
            foreach ($php as $relative) {
                if (preg_match_all('/\benum\s+\w+\s*:\s*string\s*\{(.*?)\n\}/s', $sourceOf($relative), $enums) > 0) {
                    foreach ($enums[1] as $body) {
                        preg_match_all('/\bcase\s+\w+\s*=\s*\'([a-z][a-z0-9_]*)\'/', $body, $values);
                        $notIcons = array_filter($values[1], fn (string $value): bool => ! isset($this->catalog[$value]));

                        if ($values[1] !== [] && $notIcons === []) {
                            foreach ($values[1] as $name) {
                                $record($name, $relative);
                            }
                        }
                    }
                }
            }
        }

        foreach ($php as $relative) {
            $tokens = token_get_all($sourceOf($relative));

            foreach ($this->phpIcons($tokens, $signatures, $knownSet) as [$name, $line]) {
                $record($name, $relative.($line === null ? '' : ':'.$line));
            }

            unset($tokens);
        }

        $compiler = app('blade.compiler');

        foreach ($templates as $relative) {
            $source = $sourceOf($relative);

            // What only the template itself shows: an echo inside an icon
            // span ({{ $active ? 'star' : 'star_rate' }}), and script in its
            // markup (Alpine's x-data="{ icon: 'close' }").
            if (preg_match_all(self::SPAN_BLOCK, $source, $blocks) > 0) {
                foreach ($blocks[1] as $block) {
                    foreach ($this->echoedIcons($block) as $name) {
                        $record($name, $relative);
                    }
                }
            }

            foreach ($this->scriptIcons($source, $knownSet) as [$name, $line]) {
                $record($name, $relative.':'.$line);
            }

            // A compiled template keeps no line numbers, so its icons are located by file.
            $tokens = token_get_all($compiler->compileString($source));

            foreach ($this->phpIcons($tokens, $signatures, $knownSet) as [$name]) {
                $record($name, $relative);
            }

            unset($tokens, $source);
        }

        foreach ($scripts as $relative) {
            foreach ($this->scriptIcons($sourceOf($relative), $knownSet) as [$name, $line]) {
                $record($name, $relative.':'.$line);
            }
        }

        ksort($found);

        $invalid = $missing = [];

        foreach ($found as $name => $places) {
            if ($this->catalog !== [] && ! isset($this->catalog[$name])) {
                $invalid[$name] = array_keys($places);
                unset($found[$name]);

                continue;
            }

            if (! isset($knownSet[$name])) {
                $missing[$name] = array_keys($places);
            }
        }

        $unused = array_values(array_diff($known, array_keys($found)));
        $used = array_map(static fn (array $places): array => array_keys($places), $found);

        return new IconUsageReport($used, $invalid, $missing, $unused, $this->catalog !== []);
    }

    /**
     * A token's id: PHP's constant for a keyword token, the character's code for a one-character token.
     *
     * @param  array{int, string, int}|string  $token
     */
    public static function id(array|string $token): int
    {
        return is_array($token) ? $token[0] : ord($token);
    }

    /**
     * @param  array{int, string, int}|string  $token
     */
    public static function text(array|string $token): string
    {
        return is_array($token) ? $token[1] : $token;
    }

    /**
     * @param  array{int, string, int}|string  $token
     */
    public static function line(array|string $token): int
    {
        return is_array($token) ? $token[2] : 0;
    }

    /**
     * The text inside a string literal's quotes when the token is one and it is shaped like an icon's name; anything else is an empty string.
     *
     * @param  array{int, string, int}|string  $token
     */
    private static function nameOf(array|string $token): string
    {
        $name = self::literal($token);

        return preg_match(self::NAME, $name) === 1 ? $name : '';
    }

    /**
     * The text inside a string literal's quotes; anything else is an empty string.
     *
     * @param  array{int, string, int}|string  $token
     */
    public static function literal(array|string $token): string
    {
        return is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING ? stripslashes(substr($token[1], 1, -1)) : '';
    }

    /**
     * For every token, the index of the previous one that is neither whitespace nor a comment; -1 before the first.
     *
     * @param  list<array{int, string, int}|string>  $tokens
     * @return array<int, int>
     */
    public static function previousSignificant(array $tokens): array
    {
        $previous = [];
        $last = -1;

        foreach ($tokens as $index => $token) {
            $previous[$index] = $last;

            if (! in_array(self::id($token), self::SKIPPED, true)) {
                $last = $index;
            }
        }

        return $previous;
    }

    /**
     * The first token at or after a position that is neither whitespace nor a comment.
     *
     * @param  list<array{int, string, int}|string>  $tokens
     */
    public static function nextSignificant(array $tokens, int $from): ?int
    {
        for ($i = $from; $i < count($tokens); $i++) {
            if (! in_array(self::id($tokens[$i]), self::SKIPPED, true)) {
                return $i;
            }
        }

        return null;
    }

    /**
     * The icons in one piece of PHP (a compiled template counts), by where each string sits.
     *
     * @param  list<array{int, string, int}|string>  $tokens
     * @param  array<string, true>  $knownSet
     * @return list<array{string, int|null}> icon name and its line
     */
    private function phpIcons(array $tokens, IconSignatures $signatures, array $knownSet): array
    {
        $icons = [];
        $previous = self::previousSignificant($tokens);
        $count = count($tokens);
        $withCatalog = $this->catalog !== [];

        $depth = 0;
        $class = '';
        $functionWaiting = null;
        /** @var list<array{string, int}> $functions the function bodies that are open, innermost last: name and the depth of their body */
        $functions = [];
        /** @var array<int, array{array{kind: string, class: string|null, name: string}, int}> $arguments the strings that are a whole positional argument: token index => the call and the argument's position */
        $arguments = [];
        /** @var array<int, list<int>> $lists the strings that are a value of a list literal's own items: the list's "[" => their token indexes */
        $lists = [];

        $id = static fn (int $at): int => $at >= 0 ? self::id($tokens[$at]) : -1;
        $text = static fn (int $at): string => $at >= 0 ? self::text($tokens[$at]) : '';
        $literal = static fn (int $at): string => $at >= 0 ? self::literal($tokens[$at]) : '';
        $namesIcon = static fn (string $word): bool => preg_match(self::NAMES_AN_ICON, $word) === 1;
        $holdsIcon = static fn (string $word): bool => preg_match(self::HOLDS_AN_ICON, $word) === 1 && preg_match(self::DESCRIBES_AN_ICON, $word) !== 1;

        for ($i = 0; $i < $count; $i++) {
            $tokenId = $id($i);
            $piece = $text($i);

            if ($tokenId === T_INLINE_HTML) {
                if (preg_match_all(self::SPAN, $piece, $spans) > 0) {
                    foreach ($spans[1] as $name) {
                        $icons[] = [$name, null];
                    }
                }

                continue;
            }

            if ($tokenId === T_CURLY_OPEN || $tokenId === T_DOLLAR_OPEN_CURLY_BRACES) {
                $depth++;

                continue;
            }

            // A type is declared here — unless this is a "X::class" reference, which is no declaration.
            if (in_array($tokenId, [T_CLASS, T_TRAIT, T_INTERFACE, T_ENUM], true) && $id($previous[$i]) !== T_DOUBLE_COLON) {
                $next = self::nextSignificant($tokens, $i + 1);

                if ($next !== null && $id($next) === T_STRING) {
                    $class = $text($next);
                }

                continue;
            }

            if ($tokenId === T_FUNCTION) {
                $next = self::nextSignificant($tokens, $i + 1);
                $functionWaiting = $next !== null && $id($next) === T_STRING ? $text($next) : '';

                continue;
            }

            if ($tokenId === ord('{')) {
                $depth++;

                if ($functionWaiting !== null) {
                    $functions[] = [$functionWaiting, $depth];
                    $functionWaiting = null;
                }

                continue;
            }

            if ($tokenId === ord('}')) {
                if ($functions !== [] && $functions[array_key_last($functions)][1] === $depth) {
                    array_pop($functions);
                }

                $functionWaiting = null;
                $depth--;

                continue;
            }

            if ($tokenId === ord(';')) {
                $functionWaiting = null;

                continue;
            }

            if ($tokenId === ord('(')) {
                $call = $this->callAt($tokens, $previous, $i, $class);

                if ($call !== null) {
                    $this->readArguments($tokens, $previous, $i, $call, $arguments);
                }

                continue;
            }

            if ($tokenId === ord('[')) {
                // A list literal: not an index into something ([ follows a name, a variable or a closing bracket).
                $before = $previous[$i];

                if (! ($before >= 0 && in_array($id($before), [ord(']'), ord(')'), ord('}'), T_VARIABLE, T_STRING], true))) {
                    $lists[$i] = $this->listValues($tokens, $previous, $i);
                }

                continue;
            }

            if ($tokenId !== T_CONSTANT_ENCAPSED_STRING) {
                continue;
            }

            $name = stripslashes(substr($piece, 1, -1));

            if (preg_match(self::NAME, $name) !== 1) {
                continue;
            }

            $p = $previous[$i];
            $q = $p >= 0 ? $previous[$p] : -1;
            $r = $q >= 0 ? $previous[$q] : -1;
            $used = false;

            if ($id($p) === T_DOUBLE_ARROW) {
                // 'icon' => name, or a component attribute compiled to the same shape.
                if ($namesIcon($literal($q))) {
                    $used = true;
                }
            } elseif ($id($p) === ord(':') && $id($q) === T_STRING && $namesIcon($text($q)) && in_array($text($r), ['(', ','], true)) {
                // A named argument: icon: name, glyphIcon: name.
                $used = true;
            } elseif ($id($p) === ord('=')) {
                // $tabIcon = name, $this->icon = name, $card['icon'] = name.
                $key = $id($q) === ord(']') ? $previous[$q] : -1;
                $open = $key >= 0 ? $previous[$key] : -1;

                $used = ($id($q) === T_VARIABLE && $namesIcon(substr($text($q), 1)))
                    || ($id($q) === T_STRING && $namesIcon($text($q)) && $id($r) === T_OBJECT_OPERATOR)
                    || ($key >= 0 && $id($open) === ord('[') && $namesIcon($literal($key)));
            }

            // Inside a method whose name says icon, what it returns is icons: a name it returns, a ternary's results, a match arm's value.
            $returnsIt = $id($p) === T_RETURN
                || in_array($id($p), [ord('?'), ord(':')], true)
                || ($id($p) === T_DOUBLE_ARROW && ! in_array($id($q), [T_CONSTANT_ENCAPSED_STRING, T_VARIABLE], true));

            if (! $used && $withCatalog && $functions !== [] && $holdsIcon($functions[array_key_last($functions)][0]) && $returnsIt) {
                $used = true;
            }

            if ($used) {
                $icons[] = [$name, self::line($tokens[$i])];
            }
        }

        foreach ($arguments as $at => [$call, $position]) {
            $name = self::nameOf($tokens[$at]);

            if (preg_match(self::NAME, $name) === 1 && $signatures->isIconPosition($call, $position)) {
                $icons[] = [$name, self::line($tokens[$at])];
            }
        }

        foreach ($lists as $values) {
            $names = [];

            foreach ($values as $at) {
                $names[] = self::nameOf($tokens[$at]);
            }

            // A list of icons holds nothing but icon names, and more than half of them are registered ones.
            $notNames = array_filter($names, static fn (string $name): bool => preg_match(self::NAME, $name) !== 1);
            $known = array_filter($names, static fn (string $name): bool => isset($knownSet[$name]));

            if (count($names) >= 2 && $notNames === [] && count($known) * 2 > count($names)) {
                foreach ($values as $at) {
                    $icons[] = [self::nameOf($tokens[$at]), self::line($tokens[$at])];
                }
            }
        }

        return $icons;
    }

    /**
     * The call whose argument list opens at a "(" token, when it is one.
     *
     * @param  list<array{int, string, int}|string>  $tokens
     * @param  array<int, int>  $previous
     * @return array{kind: string, class: string|null, name: string}|null
     */
    private function callAt(array $tokens, array $previous, int $open, string $class): ?array
    {
        $name = $previous[$open];

        if ($name < 0 || self::id($tokens[$name]) !== T_STRING) {
            return null;
        }

        $before = $previous[$name];
        $beforeId = $before >= 0 ? self::id($tokens[$before]) : -1;
        $called = self::text($tokens[$name]);

        // A declaration, or nothing the name could belong to.
        if (in_array($beforeId, [T_FUNCTION, T_FN, -1], true)) {
            return null;
        }

        if ($beforeId === T_NEW) {
            return ['kind' => 'constructor', 'class' => $called, 'name' => '__construct'];
        }

        if ($beforeId === T_DOUBLE_COLON) {
            $owner = $previous[$before];
            $ownerName = $owner >= 0 && self::id($tokens[$owner]) === T_STRING ? self::text($tokens[$owner]) : null;
            $ownerName = in_array(strtolower((string) $ownerName), ['self', 'static'], true) ? $class : $ownerName;

            return ['kind' => 'method', 'class' => $ownerName, 'name' => $called];
        }

        if (in_array($beforeId, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)) {
            $object = $previous[$before];
            $resolved = $object >= 0 && self::id($tokens[$object]) === ord(')') ? $this->classResolvedByContainer($tokens, $previous, $object) : null;

            // $this->method( is this class's method; app(X::class)->method( is X's; any other object's is whatever class has such a method.
            $ownerClass = $object >= 0 && self::id($tokens[$object]) === T_VARIABLE && strtolower(self::text($tokens[$object])) === '$this' ? $class : $resolved;

            return ['kind' => 'method', 'class' => $ownerClass, 'name' => $called];
        }

        return ['kind' => 'function', 'class' => null, 'name' => $called];
    }

    /**
     * The class a container call hands a method to: app(X::class)->method( is X's method.
     *
     * @param  list<array{int, string, int}|string>  $tokens
     * @param  array<int, int>  $previous
     */
    private function classResolvedByContainer(array $tokens, array $previous, int $close): ?string
    {
        $open = $this->matchingOpen($tokens, $close);
        $container = $open >= 0 ? $previous[$open] : -1;

        if ($container < 0 || self::id($tokens[$container]) !== T_STRING || ! in_array(strtolower(self::text($tokens[$container])), ['app', 'resolve'], true)) {
            return null;
        }

        $class = self::nextSignificant($tokens, $open + 1);
        $colons = $class !== null && self::id($tokens[$class]) === T_STRING ? self::nextSignificant($tokens, $class + 1) : null;
        $classWord = $colons !== null && self::id($tokens[$colons]) === T_DOUBLE_COLON ? self::nextSignificant($tokens, $colons + 1) : null;

        return $classWord !== null && self::id($tokens[$classWord]) === T_CLASS ? self::text($tokens[$class]) : null;
    }

    /**
     * Note every string that is the whole of a positional argument of the call whose list opens at a "(" token.
     *
     * @param  list<array{int, string, int}|string>  $tokens
     * @param  array<int, int>  $previous
     * @param  array{kind: string, class: string|null, name: string}  $call
     * @param  array<int, array{array{kind: string, class: string|null, name: string}, int}>  $arguments
     */
    private function readArguments(array $tokens, array $previous, int $open, array $call, array &$arguments): void
    {
        $depth = 0;
        $position = 0;
        $start = self::nextSignificant($tokens, $open + 1);
        $close = null;

        // An argument ends at a comma that sits directly in the list; brackets inside an argument are part of it.
        for ($i = $open; $i < count($tokens); $i++) {
            $id = self::id($tokens[$i]);

            if (in_array($id, [ord('('), ord('['), ord('{'), T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                $depth++;
            } elseif (in_array($id, [ord(')'), ord(']'), ord('}')], true)) {
                $depth--;

                if ($depth === 0 && $id === ord(')')) {
                    $close = $i;

                    break;
                }
            } elseif ($depth === 1 && $id === ord(',')) {
                $this->noteArgument($tokens, $start, $previous[$i], $call, $position, $arguments);
                $position++;
                $start = self::nextSignificant($tokens, $i + 1);
            }
        }

        // The last argument ends at the closing parenthesis; without one the source is incomplete and nothing is noted.
        if ($close !== null && $start !== null && $start < $close) {
            $this->noteArgument($tokens, $start, $previous[$close], $call, $position, $arguments);
        }
    }

    /**
     * @param  list<array{int, string, int}|string>  $tokens
     * @param  array{kind: string, class: string|null, name: string}  $call
     * @param  array<int, array{array{kind: string, class: string|null, name: string}, int}>  $arguments
     */
    private function noteArgument(array $tokens, ?int $start, int $end, array $call, int $position, array &$arguments): void
    {
        // Only when the string is the whole argument: "start" is the string and nothing follows it before the separator.
        if ($start === null || $start < 0 || $start !== $end || self::id($tokens[$start]) !== T_CONSTANT_ENCAPSED_STRING) {
            return;
        }

        $arguments[$start] = [$call, $position];
    }

    /**
     * The index of the "(" that a ")" token closes; -1 when there is none.
     *
     * @param  list<array{int, string, int}|string>  $tokens
     */
    private function matchingOpen(array $tokens, int $close): int
    {
        $depth = 0;

        for ($i = $close; $i >= 0; $i--) {
            if (self::id($tokens[$i]) === ord(')')) {
                $depth++;
            } elseif (self::id($tokens[$i]) === ord('(')) {
                $depth--;

                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return -1;
    }

    /**
     * The strings that are the values of a list literal's own items (a nested list is one item; so is a key).
     *
     * @param  list<array{int, string, int}|string>  $tokens
     * @param  array<int, int>  $previous
     * @return list<int>
     */
    private function listValues(array $tokens, array $previous, int $open): array
    {
        $values = [];
        $depth = 0;

        for ($i = $open; $i < count($tokens); $i++) {
            $id = self::id($tokens[$i]);

            if ($id === ord('[')) {
                $depth++;
            } elseif ($id === ord(']')) {
                $depth--;

                if ($depth === 0) {
                    break;
                }
            } elseif ($depth === 1 && $id === T_CONSTANT_ENCAPSED_STRING && in_array(self::id($tokens[max($previous[$i], 0)]), [ord('['), ord(',')], true) && self::id($tokens[self::nextSignificant($tokens, $i + 1) ?? $i]) !== T_DOUBLE_ARROW) {
                $values[] = $i;
            }
        }

        return $values;
    }

    /**
     * The icons in a script (or a template's markup), which has no tokens to walk.
     *
     * @param  array<string, true>  $knownSet
     * @return list<array{string, int}>
     */
    private function scriptIcons(string $source, array $knownSet): array
    {
        $icons = [];
        $lineAt = static fn (int $offset): int => substr_count($source, "\n", 0, $offset) + 1;

        /** @var array<int, array{string, int}> $patterns a pattern and the group that holds the name */
        $patterns = [[self::SPAN, 1], [self::SCRIPT_PROPERTY, 2], [self::SCRIPT_CALL, 2]];

        foreach ($patterns as [$pattern, $group]) {
            if (preg_match_all($pattern, $source, $matches, PREG_OFFSET_CAPTURE) > 0) {
                foreach ($matches[$group] as [$name, $offset]) {
                    $icons[] = [$name, $lineAt($offset)];
                }
            }
        }

        if (preg_match_all(self::SCRIPT_LIST, $source, $lists, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($lists[1] as [$items, $offset]) {
                $names = $this->scriptListNames($items);
                $known = count(array_filter($names, static fn (string $name): bool => isset($knownSet[$name])));

                // A list of icons holds nothing but icon names, and more than half of them are registered ones.
                if (count($names) >= 2 && $known * 2 > count($names)) {
                    foreach ($names as $name) {
                        $icons[] = [$name, $lineAt($offset)];
                    }
                }
            }
        }

        return $icons;
    }

    /**
     * The names an echo inside an icon span can produce: a ternary's or a null-coalescing's results, or the whole echo.
     * A condition's own words are not among them ({{ $row['status'] === 'draft' ? 'edit' : 'history' }}).
     *
     * @return list<string>
     */
    private function echoedIcons(string $block): array
    {
        $names = [];

        if (preg_match_all(self::ECHO, $block, $echoes) === 0) {
            return $names;
        }

        foreach ($echoes[1] as $echo) {
            $echo = trim(preg_replace('/^!!|!!$/', '', trim($echo)) ?? '');

            if (preg_match(self::ECHOED_ONLY, $echo, $whole) === 1) {
                $names[] = $whole[2];
            }

            foreach ($this->resultsAtTopLevel($echo) as $name) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * The quoted names that are a ternary's or a null-coalescing's result at the top level of an expression.
     * Inside brackets is not the top level: in $icons[$type ?? 'board_game'] ?? 'casino' only "casino" is a result.
     *
     * @return list<string>
     */
    private function resultsAtTopLevel(string $expression): array
    {
        $names = [];
        $length = strlen($expression);
        $depth = 0;

        for ($i = 0; $i < $length; $i++) {
            $char = $expression[$i];

            if ($char === "'" || $char === '"') {
                // Skip the literal.
                for ($i++; $i < $length && $expression[$i] !== $char; $i += $expression[$i] === '\\' ? 2 : 1) {
                }

                continue;
            }

            if (str_contains('([{', $char)) {
                $depth++;

                continue;
            }

            if (str_contains(')]}', $char)) {
                $depth--;

                continue;
            }

            // An operator of the expression itself: not one inside brackets, and not "::".
            if ($depth !== 0 || ! in_array($char, ['?', ':'], true) || ($char === ':' && ($expression[$i + 1] ?? '') === ':')) {
                continue;
            }

            $rest = ltrim(substr($expression, $i + 1));

            if (preg_match('/^([\'"])([a-z][a-z0-9]*(?:_[a-z0-9]+)*)\1/', $rest, $result) === 1) {
                $names[] = $result[2];
                $i = $length - strlen($rest) + strlen($result[0]) - 1;
            }
        }

        return $names;
    }

    /**
     * The names in a script's list when every item is a plain quoted name; otherwise none — a map, or anything else, is no list of icons.
     *
     * @return list<string>
     */
    private function scriptListNames(string $items): array
    {
        if (str_contains($items, '=>')) {
            return [];
        }

        $names = [];

        $pieces = preg_split('/\s*,\s*/', trim($items));

        foreach (is_array($pieces) ? $pieces : [] as $item) {
            if (preg_match(self::QUOTED_NAME, $item, $match) !== 1 || $match[0] !== $item) {
                return [];
            }

            $names[] = $match[2];
        }

        return array_values(array_unique($names));
    }

    /** @return array<string, true> */
    private function readCatalog(): array
    {
        $catalog = [];

        $lines = is_readable($this->catalogPath) ? file($this->catalogPath) : false;

        if (is_array($lines)) {
            foreach ($lines as $line) {
                $parts = preg_split('/\s+/', trim($line));
                if ($parts !== false && count($parts) === 2) {
                    $catalog[$parts[0]] = true;
                }
            }
        }

        return $catalog;
    }
}
