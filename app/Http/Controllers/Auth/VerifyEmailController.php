<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Support\PostAuthenticationRedirect;
use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\Auth\EmailVerificationRequest;
use Illuminate\Http\RedirectResponse;

class VerifyEmailController extends Controller
{
    /**
     * Mark the authenticated user's email address as verified.
     */
    public function __invoke(EmailVerificationRequest $request): RedirectResponse
    {
        $user = authenticatedUser();
        $dashboard = route('dashboard', absolute: false).'?verified=1';

        if ($user->hasVerifiedEmail()) {
            return PostAuthenticationRedirect::intended($user, $dashboard);
        }

        if ($user->markEmailAsVerified()) {
            // User implements MustVerifyEmail, so Verified()'s constructor
            // type-checks directly — no runtime assert needed.
            event(new Verified($user));
        }

        return PostAuthenticationRedirect::intended($user, $dashboard);
    }
}
