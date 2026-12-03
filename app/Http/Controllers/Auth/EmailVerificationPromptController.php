<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Support\PostAuthenticationRedirect;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class EmailVerificationPromptController extends Controller
{
    /**
     * Display the email verification prompt.
     */
    public function __invoke(Request $request): RedirectResponse|View
    {
        $user = authenticatedUser();

        // A verified member is done with this page: on with the redirect every
        // authentication step shares — the area screen first while onboarding
        // is pending, so a parked share-link destination is not consumed here.
        return $user->hasVerifiedEmail()
            ? PostAuthenticationRedirect::intended($user, route('dashboard', absolute: false))
            : view('auth.verify-email');
    }
}
