<?php

namespace App\Listeners;

use App\Notifications\GuestTicketConfirmation;
use Escalated\Laravel\Events\TicketCreated;
use Illuminate\Support\Facades\Notification;

/**
 * Sends the neutral GuestTicketConfirmation mail to guest tickets created
 * through the public contact form.
 *
 * Companion to SuppressGuestNewTicketNotifications: that listener suppresses
 * the vendor's verbatim NewTicketNotification to guest addresses (relay
 * defense), this listener provides the replacement — a mail carrying only
 * the ticket reference and portal pointer. Registered requesters (signed-in
 * users) keep the vendor mail and never hit this listener's guest branch.
 *
 * Registered by event auto-discovery ONLY.
 */
class SendGuestTicketConfirmation
{
    public function handle(TicketCreated $event): void
    {
        $ticket = $event->ticket;
        $guestEmail = $ticket->guestNotificationEmail();

        if (! is_string($guestEmail) || $guestEmail === '') {
            return;
        }

        Notification::route('mail', $guestEmail)->notify(new GuestTicketConfirmation($ticket));
    }
}
