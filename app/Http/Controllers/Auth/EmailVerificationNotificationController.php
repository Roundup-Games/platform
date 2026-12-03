<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Support\PostAuthenticationRedirect;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class EmailVerificationNotificationController extends Controller
{
    /**
     * Send a new email verification notification.
     */
    public function store(Request $request): RedirectResponse
    {
        $user = authenticatedUser();

        // A member who is verified already gets no second link: the redirect
        // every authentication step shares, which leaves a parked share-link
        // destination alone while onboarding is pending.
        if ($user->hasVerifiedEmail()) {
            return PostAuthenticationRedirect::intended($user, route('dashboard', absolute: false));
        }

        $user->sendEmailVerificationNotification();

        return back()->with('status', 'verification-link-sent');
    }
}
