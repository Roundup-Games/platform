<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureProfileComplete
{
    /**
     * Redirect authenticated users to onboarding if their profile is incomplete.
     * Skip for onboarding routes themselves and logout.
     *
     * The page the member asked for is parked first (`url.intended`), the way
     * the auth wall parks it for a guest: SetHomeArea sends the member on to
     * it once the area screen is finished (R010). A member who is signed in,
     * has not finished onboarding and follows a share link thus reaches their
     * game, as a guest does — the gate used to send them to the area screen
     * and drop where they asked to go.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null && ! $user->profile_complete) {
            $allowedRoutes = [
                'onboarding.index',
                'logout',
                'profile.show',
                'profile.edit',
            ];

            if (! in_array($request->route()?->getName(), $allowedRoutes, true)) {
                self::parkRequestedPage($request);

                return redirect()->route('onboarding.index');
            }
        }

        return $next($request);
    }

    /**
     * Keep the page a gated request asked for, for the redirect that ends
     * onboarding. `url.intended` is Laravel's key: redirect()->intended() and
     * SetHomeArea both consume it.
     *
     * Page requests only: a Livewire update or a JSON call has no page to
     * come back to. The request's own URI, path and query as the browser sent
     * them: relative, so it can only ever lead back to this origin.
     */
    private static function parkRequestedPage(Request $request): void
    {
        if (! $request->isMethod('GET') || $request->expectsJson()) {
            return;
        }

        $uri = $request->getRequestUri();

        // Not a page of this app unless it starts with exactly one slash
        // ("//" is a protocol-relative URL to another host).
        if (str_starts_with($uri, '/') && ! str_starts_with($uri, '//')) {
            $request->session()->put('url.intended', $uri);
        }
    }
}
