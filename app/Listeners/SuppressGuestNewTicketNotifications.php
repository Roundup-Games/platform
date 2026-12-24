<?php

namespace App\Listeners;

use Escalated\Laravel\Notifications\NewTicketNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Log;

/**
 * Blocks the Escalated package's NewTicketNotification mail to GUEST
 * addresses (unverified emails typed into the public contact form).
 *
 * Why: the vendor mail carries the submitter's subject + description
 * verbatim to whatever address the submitter supplied. In Dec 2026 a probe
 * wave (17 scripted "Test" submissions with rotating gmail addresses in a
 * single day) demonstrated that this turns the platform into an open relay
 * — arbitrary 5000-char content from noreply@roundup.games to arbitrary
 * addresses, gated only by a per-IP throttle. Suppressing the verbatim
 * mail closes the relay; the guest instead receives the neutral
 * GuestTicketConfirmation (reference number only, zero attacker-controlled
 * content) from SendGuestTicketConfirmation.
 *
 * Scope is deliberately narrow:
 * - Only AnonymousNotifiable (guests). Registered requesters keep the
 *   vendor mail — they are authenticated accounts, and the requester's own
 *   email matching the guest email is already excluded by the vendor's
 *   guestNotificationEmail().
 * - Only NewTicketNotification. TicketReplyNotification (staff-authored),
 *   TicketStatusChangedNotification (neutral vendor strings) and agent mail
 *   are unaffected.
 *
 * Registered by event auto-discovery ONLY — the same invariant as
 * TagProjectMail (tests/Feature/Platform/ListenerRegistrationTest.php).
 *
 * NotificationSending dispatches via events->until(): returning false
 * halts the send for this notification/notifiable pair only.
 */
class SuppressGuestNewTicketNotifications
{
    public function handle(NotificationSending $event): ?bool
    {
        if (! $event->notification instanceof NewTicketNotification) {
            return null;
        }

        if (! $event->notifiable instanceof AnonymousNotifiable) {
            return null;
        }

        // One line per suppressed send: the audit trail that the relay is
        // closed, readable on the worker without opening the database.
        Log::info('support.guest_verbatim_mail_suppressed', [
            'ticket_id' => $event->notification->ticket->id,
            'reference' => $event->notification->ticket->reference,
        ]);

        return false;
    }
}
