<?php

namespace App\Support;

/**
 * Which parameters a called function or method takes, by position.
 *
 * IconUsage uses it to tell an argument that lands on a parameter called
 * $icon from any other argument: buildCard('key', 'title', 'text', 'group', …)
 * is an icon position only because buildCard's fourth parameter is $icon.
 *
 * Every function and method of the scanned PHP is indexed by name. A call on
 * an object whose class is unknown falls back to every method of that name:
 * when any of them takes an $icon at that position, the argument counts.
 */
final class IconSignatures
{
    /** @var array<string, list<string>> lower-case function name => parameter names */
    private array $functions = [];

    /** @var array<string, array<string, list<string>>> class => lower-case method name => parameter names */
    private array $methods = [];

    /** @var array<string, list<list<string>>> lower-case method name => the parameter lists of every class that has it */
    private array $methodsOfAnyClass = [];

    /** @var array<string, list<string>> PHP's own functions, looked up once */
    private array $builtins = [];

    /**
     * Index every function and method declared in one PHP source.
     *
     * @param  list<array{int, string, int}|string>  $tokens  token_get_all() of the source
     */
    public function index(array $tokens): void
    {
        $previous = IconUsage::previousSignificant($tokens);
        $count = count($tokens);
        $class = '';

        for ($i = 0; $i < $count; $i++) {
            $id = IconUsage::id($tokens[$i]);

            // A type is declared here — unless this is a "X::class" reference, which is no declaration.
            if (in_array($id, [T_CLASS, T_TRAIT, T_INTERFACE, T_ENUM], true) && IconUsage::id($tokens[max($previous[$i], 0)]) !== T_DOUBLE_COLON) {
                $next = IconUsage::nextSignificant($tokens, $i + 1);

                if ($next !== null && IconUsage::id($tokens[$next]) === T_STRING) {
                    $class = IconUsage::text($tokens[$next]);
                }

                continue;
            }

            if ($id !== T_FUNCTION) {
                continue;
            }

            $next = IconUsage::nextSignificant($tokens, $i + 1);

            // A reference is returned by reference: function &name(.
            if ($next !== null && IconUsage::id($tokens[$next]) === ord('&')) {
                $next = IconUsage::nextSignificant($tokens, $next + 1);
            }

            $name = $next !== null && IconUsage::id($tokens[$next]) === T_STRING ? IconUsage::text($tokens[$next]) : '';
            $open = $next !== null ? IconUsage::nextSignificant($tokens, $next + 1) : null;

            // An anonymous function has no name to index; what follows a name is its "(".
            if ($name === '' || $open === null || IconUsage::id($tokens[$open]) !== ord('(')) {
                continue;
            }

            $parameters = [];
            $depth = 0;

            for ($j = $open; $j < $count && $depth >= 0; $j++) {
                $parameter = IconUsage::id($tokens[$j]);

                if ($parameter === ord('(')) {
                    $depth++;
                } elseif ($parameter === ord(')')) {
                    $depth--;
                } elseif ($parameter === T_VARIABLE && $depth === 1) {
                    $parameters[] = substr(IconUsage::text($tokens[$j]), 1);
                }
            }

            $lower = strtolower($name);

            if ($class !== '') {
                $this->methods[$class][$lower] = $parameters;
                $this->methodsOfAnyClass[$lower][] = $parameters;
            } else {
                $this->functions[$lower] = $parameters;
            }
        }
    }

    /**
     * Does the argument at a position land on a parameter whose name says icon?
     *
     * @param  array{kind: string, class: string|null, name: string}  $call
     */
    public function isIconPosition(array $call, int $position): bool
    {
        $lower = strtolower($call['name']);

        $class = $call['class'];

        $candidates = match ($call['kind']) {
            'function' => [$this->functions[$lower] ?? $this->builtin($lower)],
            'constructor' => [$class === null ? [] : ($this->methods[$class]['__construct'] ?? [])],
            default => ($class !== null && isset($this->methods[$class][$lower]))
                ? [$this->methods[$class][$lower]]
                : ($this->methodsOfAnyClass[$lower] ?? []),
        };

        foreach ($candidates as $parameters) {
            if (isset($parameters[$position]) && preg_match(IconUsage::HOLDS_AN_ICON, $parameters[$position]) === 1 && preg_match(IconUsage::DESCRIBES_AN_ICON, $parameters[$position]) !== 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function builtin(string $function): array
    {
        if (! array_key_exists($function, $this->builtins)) {
            $this->builtins[$function] = function_exists($function)
                ? array_map(static fn (\ReflectionParameter $parameter): string => $parameter->getName(), (new \ReflectionFunction($function))->getParameters())
                : [];
        }

        return $this->builtins[$function];
    }
}
