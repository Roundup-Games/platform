<?php

namespace App\Http\Middleware;

use Filament\Facades\Filament;
use Illuminate\Auth\Middleware\Authenticate as Middleware;
use Illuminate\Http\Request;

class AuthenticateFilament extends Middleware
{
    /**
     * Redirect unauthenticated guests to the platform login page
     * (with an intended URL back to the admin panel).
     */
    protected function redirectTo(Request $request): ?string
    {
        if (! $request->expectsJson()) {
            return route('login');
        }

        return null;
    }

    /**
     * Authenticate the user and verify panel access.
     *
     * - Guests → redirect to platform login
     * - Authenticated without panel access → 403 (handled by our exception handler)
     *
     * @param  array<array-key, mixed>  $guards
     */
    protected function authenticate($request, array $guards): void
    {
        $guard = Filament::auth();

        if (! $guard->check()) {
            $this->unauthenticated($request, $guards);
        }

        $this->auth->shouldUse(Filament::getAuthGuard());

        $user = $guard->user();

        if ($user === null) {
            $this->unauthenticated($request, $guards);
        }

        $panel = Filament::getCurrentOrDefaultPanel();

        abort_unless($panel !== null && $user->canAccessPanel($panel), 403);
    }
}
