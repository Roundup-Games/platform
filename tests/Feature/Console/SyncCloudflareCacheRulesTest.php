<?php

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;

// 2026-11-04 incident regression guard: the Cloudflare "Public pages" cache
// rule must exclude every path whose page embeds per-session state. The
// previous catch-all (locale prefix + cookie bypass only) let the edge cache
// /en/login — serving all cookieless visitors one dead CSRF token with no
// Set-Cookie. Drives the command through its public artisan surface with the
// Cloudflare API faked (no reflection: CI promotes non-compound `use`
// warnings on global classes to exceptions — see the BackedEnum precedent).

beforeEach(function () {
    config([
        'services.cloudflare.zone_id' => 'test-zone',
        'services.cloudflare.api_token' => 'test-token',
    ]);

    // Empty current ruleset: the command reports its full desired rule set.
    Http::fake([
        'api.cloudflare.com/*/rulesets/phases/http_request_cache_settings/entrypoint' => Http::response([
            'result' => ['id' => 'rs-test', 'rules' => []],
            'success' => true,
        ]),
    ]);
});

function cf_dry_run_output(): string
{
    $exitCode = Artisan::call('cloudflare:cache-rules', ['--dry-run' => true]);
    expect($exitCode)->toBe(0);

    return (string) preg_replace('/\s+/', ' ', Artisan::output());
}

/**
 * The "Public pages" rule's expression, as the command would apply it.
 */
function cf_public_rule_expression(): string
{
    preg_match('/\[roundup-auto\] Public pages.*?Expression:\s*(.*?)\s*Edge TTL:/', cf_dry_run_output(), $matches);

    return $matches[1] ?? '';
}

/**
 * Would Cloudflare cache this request under the "Public pages" rule?
 *
 * @param  array{path: string, cookie?: string}  $request
 */
function cf_public_rule_caches(array $request): bool
{
    return (new CfRulesetExpression(cf_public_rule_expression()))
        ->matches(['path' => $request['path'], 'cookie' => $request['cookie'] ?? '']);
}

/**
 * Evaluate a ruleset expression written in the vocabulary the cache rules
 * use: eq, starts_with, ends_with, contains, and, or, not, parentheses and
 * double-quoted strings. Enough to ask of a rule the question that matters
 * — would it cache this request? — instead of reading the expression as a
 * string, which cannot tell a clause inside its `not ( ... )` group from one
 * outside it.
 */
final class CfRulesetExpression
{
    /** @var list<string> */
    private array $tokens;

    private int $position = 0;

    public function __construct(string $expression)
    {
        preg_match_all('/"[^"]*"|\(|\)|,|[A-Za-z_][A-Za-z0-9_.]*/', $expression, $matches);

        /** @var list<string> $tokens */
        $tokens = array_values(array_filter($matches[0], is_string(...)));
        $this->tokens = $tokens;
    }

    /**
     * @param  array{path: string, cookie: string}  $request
     */
    public function matches(array $request): bool
    {
        $this->position = 0;
        $result = $this->or($request);

        expect($this->position)->toBe(count($this->tokens), 'the whole expression is consumed');

        return $result;
    }

    /**
     * @param  array{path: string, cookie: string}  $request
     */
    private function or(array $request): bool
    {
        $value = $this->and($request);

        while ($this->peek() === 'or') {
            $this->take();
            // The right-hand side is always evaluated, so the cursor reaches its end.
            $value = $this->and($request) || $value;
        }

        return $value;
    }

    /**
     * @param  array{path: string, cookie: string}  $request
     */
    private function and(array $request): bool
    {
        $value = $this->term($request);

        while ($this->peek() === 'and') {
            $this->take();
            $value = $this->term($request) && $value;
        }

        return $value;
    }

    /**
     * @param  array{path: string, cookie: string}  $request
     */
    private function term(array $request): bool
    {
        if ($this->peek() === 'not') {
            $this->take();

            return ! $this->term($request);
        }

        if ($this->peek() === '(') {
            $this->take();
            $value = $this->or($request);
            $this->expect(')');

            return $value;
        }

        $first = $this->take();

        if (in_array($first, ['starts_with', 'ends_with'], true)) {
            $this->expect('(');
            $field = $this->take();
            $this->expect(',');
            $argument = $this->literal();
            $this->expect(')');
            $haystack = $this->field($request, $field);

            return $first === 'starts_with' ? str_starts_with($haystack, $argument) : str_ends_with($haystack, $argument);
        }

        $operator = $this->take();
        $argument = $this->literal();
        $haystack = $this->field($request, $first);

        return match ($operator) {
            'eq' => $haystack === $argument,
            'contains' => str_contains($haystack, $argument),
            default => throw new RuntimeException("The cache rules do not use the operator '{$operator}'."),
        };
    }

    /**
     * @param  array{path: string, cookie: string}  $request
     */
    private function field(array $request, string $field): string
    {
        return match ($field) {
            'http.request.uri.path' => $request['path'],
            'http.cookie' => $request['cookie'],
            default => throw new RuntimeException("The cache rules do not use the field '{$field}'."),
        };
    }

    private function literal(): string
    {
        $token = $this->take();

        if (! str_starts_with($token, '"') || ! str_ends_with($token, '"')) {
            throw new RuntimeException("Expected a quoted string, found '{$token}'.");
        }

        return substr($token, 1, -1);
    }

    private function peek(): ?string
    {
        return $this->tokens[$this->position] ?? null;
    }

    private function take(): string
    {
        return $this->tokens[$this->position++] ?? throw new RuntimeException('The expression ended early.');
    }

    private function expect(string $token): void
    {
        expect($this->take())->toBe($token);
    }
}

describe('SyncCloudflareCacheRules — public expression exclusions', function () {
    test('excludes auth-form paths from the cached path set', function () {
        $output = cf_dry_run_output();

        expect($output)->toContain('ends_with(http.request.uri.path, "/login")')
            ->and($output)->toContain('ends_with(http.request.uri.path, "/register")')
            ->and($output)->toContain('ends_with(http.request.uri.path, "/logout")')
            ->and($output)->toContain('http.request.uri.path contains "/forgot-password"')
            ->and($output)->toContain('http.request.uri.path contains "/reset-password"')
            ->and($output)->toContain('http.request.uri.path contains "/verify-email"');
    });

    test('keeps the locale-prefix base and anonymous cookie bypass intact', function () {
        $output = cf_dry_run_output();

        expect($output)->toContain('starts_with(http.request.uri.path, "/en/")')
            ->and($output)->toContain('starts_with(http.request.uri.path, "/de/")')
            ->and($output)->toContain('not http.cookie contains "roundup-games-session"')
            ->and($output)->toContain('not http.cookie contains "XSRF-TOKEN"');
    });
});

// The exclusion list above is one half of CachePublicPages::ALWAYS_PRIVATE_ROUTES,
// and the rule overrides the origin's TTLs: a page missing here is cached
// whatever the origin says. The contact form and the invite opt-out were
// missing from it until 2026-12-24. Reading the expression cannot tell a
// clause inside its `not ( ... )` group from one outside it, so these cases
// evaluate the rule as Cloudflare would.
describe('SyncCloudflareCacheRules — the public rule, evaluated', function () {
    test('does not cache a page whose form carries a CSRF token', function (string $path) {
        expect(cf_public_rule_caches(['path' => $path]))->toBeFalse();
    })->with([
        '/en/contact',
        '/de/contact',
        '/en/invite-optout/'.str_repeat('a', 64),
        // The auth pages and the event-registration form, as before.
        '/en/login',
        '/en/events/a-game-slug/register',
    ]);

    test('still caches ordinary public pages for a visitor without a session', function (string $path) {
        expect(cf_public_rule_caches(['path' => $path]))->toBeTrue();
    })->with(['/en', '/de', '/en/about', '/de/some/public/page']);

    test('caches nothing for a visitor who has a session cookie', function () {
        expect(cf_public_rule_caches(['path' => '/en', 'cookie' => 'roundup-games-session=abc']))->toBeFalse();
        expect(cf_public_rule_caches(['path' => '/en', 'cookie' => 'other=x; XSRF-TOKEN=abc']))->toBeFalse();
    });
});

// 2026-11-12: the first --early-hints=on run hit a token without the
// zone-settings permission; the uncaught 403 also stopped the cache-rule
// sync. The toggle failure must warn and fail the exit code while the sync
// and purge still run.
describe('SyncCloudflareCacheRules — Early Hints toggle', function () {
    test('a permission failure warns but the sync and purge still run', function () {
        Http::fake([
            'api.cloudflare.com/*/settings/early_hints' => Http::response([
                'success' => false,
                'errors' => [['code' => 9109, 'message' => 'Unauthorized to access requested resource']],
            ], 403),
            'api.cloudflare.com/*/rulesets/phases/http_request_cache_settings/entrypoint' => Http::response([
                'result' => ['id' => 'rs-test', 'rules' => []],
                'success' => true,
            ]),
            'api.cloudflare.com/*/rulesets/rs-test' => Http::response(['success' => true]),
            'api.cloudflare.com/*/purge_cache' => Http::response(['success' => true]),
        ]);

        $exitCode = Artisan::call('cloudflare:cache-rules', ['--early-hints' => 'on']);
        $output = (string) preg_replace('/\s+/', ' ', Artisan::output());

        expect($exitCode)->toBe(1)
            ->and($output)->toContain('Zone → Zone Settings → Edit')
            ->and($output)->toContain('Continuing with the cache-rule sync')
            ->and($output)->toContain('Cache rules synced successfully.');

        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && str_ends_with($r->url(), '/rulesets/rs-test'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/purge_cache'));
        Exceptions::assertReported(RuntimeException::class);
    });

    test('succeeds silently when the toggle is accepted', function () {
        Http::fake([
            'api.cloudflare.com/*/settings/early_hints' => Http::response(['success' => true]),
            'api.cloudflare.com/*/rulesets/phases/http_request_cache_settings/entrypoint' => Http::response([
                'result' => ['id' => 'rs-test', 'rules' => []],
                'success' => true,
            ]),
            'api.cloudflare.com/*/rulesets/rs-test' => Http::response(['success' => true]),
            'api.cloudflare.com/*/purge_cache' => Http::response(['success' => true]),
        ]);

        $exitCode = Artisan::call('cloudflare:cache-rules', ['--early-hints' => 'on']);

        expect($exitCode)->toBe(0)
            ->and((string) preg_replace('/\s+/', ' ', Artisan::output()))->toContain('Cache rules synced successfully.');
    });

    test('lists the zone-settings permission when credentials are missing', function () {
        config(['services.cloudflare.api_token' => null]);

        $exitCode = Artisan::call('cloudflare:cache-rules');

        expect($exitCode)->toBe(1)
            ->and((string) preg_replace('/\s+/', ' ', Artisan::output()))
            ->toContain('Zone → Zone Settings → Edit (only for --early-hints)');
    });
});

// CodeRabbit on #96: a transport-level failure (timeout, connection refused)
// throws ConnectionException, not RuntimeException — without it in the catch,
// a 5-second connect blip on the toggle still aborted the sync.
test('an Early Hints connection failure also keeps the sync running', function () {
    Http::fake([
        'api.cloudflare.com/*/settings/early_hints' => Http::failedConnection(),
        'api.cloudflare.com/*/rulesets/phases/http_request_cache_settings/entrypoint' => Http::response([
            'result' => ['id' => 'rs-test', 'rules' => []],
            'success' => true,
        ]),
        'api.cloudflare.com/*/rulesets/rs-test' => Http::response(['success' => true]),
        'api.cloudflare.com/*/purge_cache' => Http::response(['success' => true]),
    ]);

    $exitCode = Artisan::call('cloudflare:cache-rules', ['--early-hints' => 'on']);

    expect($exitCode)->toBe(1)
        ->and((string) preg_replace('/\s+/', ' ', Artisan::output()))->toContain('Cache rules synced successfully.');
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/purge_cache'));
    Exceptions::assertReported(ConnectionException::class);
});
