<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\RedirectResponse;

/**
 * The one post-authentication redirect (R010).
 *
 * After sign-in, a verified e-mail, the verification notice or a re-sent
 * verification link, a member goes to the area screen while onboarding is
 * pending, and otherwise to the parked destination or the dashboard.
 *
 * `redirect()->intended()` consumes `url.intended`, so a member whose
 * onboarding is still pending is sent to the area screen first and the
 * share-link destination stays parked for SetHomeArea to honour once the
 * screen is finished. The guard lived as a copy in two controllers and was
 * missing from three others (M086/S10-T01: the verification notice, the
 * re-sent link and password confirmation); every controller under
 * App\Http\Controllers\Auth that redirects after an authentication step —
 * sign-in, a verified e-mail, the notice, the resend, password confirmation —
 * goes through here, so the rule exists once. The OAuth controller keeps its
 * own: its redirects build locale URLs and consult the Discord join intent.
 */
final class PostAuthenticationRedirect
{
    /**
     * The area screen while onboarding is pending, else the parked
     * destination, else $fallback.
     */
    public static function intended(User $user, string $fallback): RedirectResponse
    {
        if (! $user->profile_complete) {
            return redirect()->route('onboarding.index');
        }

        return redirect()->intended($fallback);
    }
}
