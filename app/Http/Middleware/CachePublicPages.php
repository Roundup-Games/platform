<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Allow CDN edge caching for public pages served to anonymous visitors.
 *
 * Works in tandem with the Cloudflare cache rules managed by
 * `php artisan cloudflare:cache-rules`.
 *
 * Strategy:
 * - For anonymous GET requests to public routes, emit cacheable headers
 *   that Cloudflare can honor (s-maxage=300 = 5 min edge TTL).
 * - For authenticated users, Laravel's session middleware already sets
 *   Cache-Control: no-cache, private — we don't override those.
 * - Cloudflare rules double-check via cookie presence (belt & suspenders).
 *
 * This middleware must run AFTER StartSession so auth()->check() works,
 * but it should be in the "web" group, not global.
 */
class CachePublicPages
{
    /** @var string[] Routes that should NEVER be edge-cached (auth-dependent content) */
    protected const ALWAYS_PRIVATE_ROUTES = [
        'dashboard',
        'profile.show',
        'profile.edit',
        'people',
        'notifications.*',
        'billing.*',
        'membership',
        'onboarding.*',
        'gm.workspace',
        // Per-user tokenized calendar feed (D123/D287): anonymous GET by
        // design (calendar clients carry no session), authenticated only by
        // the token in the URL — per-user content must never hit a shared
        // edge cache even though the request looks "anonymous".
        'ical.feed',
        // Any page that embeds a per-session CSRF token or renders an
        // auth form. Origin-level guarantee: even if an edge rule goes
        // rogue, these pages must never carry public cache headers — a
        // cached login page poisons every visitor with one dead CSRF
        // token and no Set-Cookie (2026-11-04 incident).
        'login',
        'register',
        'logout',
        'password.*',
        'verification.*',
        // Public event-registration form — POSTs a CSRF-guarded action.
        'events.register',
        // The public contact form, for the same reason. It was left out of
        // this list until 2026-12-24: the edge cached /contact with a dead
        // token and no Set-Cookie, so a cookieless visitor's first submit
        // got 419 and only the retry worked.
        'contact',
        // Two-step invite opt-out: a CSRF-guarded POST, on a URL that is
        // one recipient's own.
        'invite.optout.show',
        // Operator surfaces (separate guard; their session cookie is not
        // the main app's, so edge cookie-bypass rules cannot cover them).
        'escalated.*',
        'filament.*',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Only relax cache headers for anonymous GET requests on successful responses
        // Skip API routes (they manage their own cache headers) and non-GET methods
        if (
            $request->isMethod('GET')
            && ! $request->routeIs('api.*')
            && ! $request->is('api/*')
            && ! auth()->check()
            && $response->getStatusCode() >= 200
            && $response->getStatusCode() < 300
            && ! $this->isAlwaysPrivateRoute($request)
        ) {
            $response->headers->set(
                'Cache-Control',
                'public, max-age=60, s-maxage=300, stale-while-revalidate=60'
            );
        }

        return $response;
    }

    /**
     * Check if the current route should never be cached, even for anonymous users.
     * These routes may contain session-dependent content or CSRF tokens.
     */
    protected function isAlwaysPrivateRoute(Request $request): bool
    {
        $routeName = $request->route()?->getName() ?? '';

        foreach (static::ALWAYS_PRIVATE_ROUTES as $pattern) {
            if (str_ends_with($pattern, '.*')) {
                // Wildcard match: "notifications.*" matches "notifications.index"
                $prefix = rtrim($pattern, '.*');
                if (str_starts_with($routeName, $prefix.'.') || $routeName === $prefix) {
                    return true;
                }
            } elseif ($routeName === $pattern) {
                return true;
            }
        }

        return false;
    }
}
