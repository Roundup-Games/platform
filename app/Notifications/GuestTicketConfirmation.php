<?php

namespace App\Notifications;

use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Models\Ticket;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Route;

/**
 * Neutral confirmation mail for GUEST tickets (public contact form).
 *
 * Replaces the Escalated vendor NewTicketNotification for guests (which is
 * suppressed by SuppressGuestNewTicketNotifications) because the vendor mail
 * echoes the submitter's subject + description verbatim to an unverified
 * address — an open relay for anyone who can POST the form. This mail is
 * the anti-relay design: it contains the ticket reference and portal
 * pointer, and NOTHING the submitter wrote.
 *
 * A real visitor still gets their reference number and a way back to the
 * portal; an abuser gets a fixed-phrase email with no promotional or
 * spam-carrying capacity.
 *
 * Queued: sends during the POST request path; the Resend API call must not
 * sit on the response.
 */
class GuestTicketConfirmation extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Ticket $ticket) {}

    /**
     * Guests have no account, so mail is the only channel.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject(__('support.subject_contact_confirmation', ['reference' => $this->ticket->reference]))
            ->line(__('support.body_contact_confirmation_received'))
            ->line(__('support.body_contact_confirmation_reference', ['reference' => $this->ticket->reference]));

        $portalUrl = $this->portalUrl();

        if ($portalUrl !== null) {
            $mail->line(__('support.body_contact_confirmation_portal'))
                ->action(__('support.action_open_support_portal'), $portalUrl);
        }

        return $mail
            ->line(__('support.body_contact_confirmation_keep_reference'));
    }

    /**
     * Guest portal entry point — same target the vendor guest mail uses
     * (Escalated\Laravel\Notifications\Concerns\MailsGuests::ticketUrl):
     * the create/lookup page when guest tickets are enabled, otherwise
     * no link at all.
     */
    private function portalUrl(): ?string
    {
        return Route::has('escalated.guest.tickets.create') && EscalatedSettings::guestTicketsEnabled()
            ? route('escalated.guest.tickets.create')
            : null;
    }
}
