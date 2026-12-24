<?php

use App\Listeners\SuppressGuestNewTicketNotifications;
use App\Models\User;
use App\Notifications\GuestTicketConfirmation;
use App\Services\TicketPayloadRenderer;
use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Models\Department;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Notifications\NewTicketNotification;
use Escalated\Laravel\Notifications\TicketStatusChangedNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;
use Tests\Helpers\RenderedMail;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\post;

/**
 * The anti-relay mail contract for guest tickets.
 *
 * The public contact form hands the platform an arbitrary email address and
 * arbitrary 5000-char content. The Escalated vendor NewTicketNotification
 * echoes that subject + description verbatim to the supplied address — a
 * Dec 2026 probe wave (17 scripted "Test" submissions with rotating gmail
 * addresses in one day) proved the pipe is actively targeted. The contract
 * pinned here:
 *
 * 1. Guests NEVER receive the vendor verbatim mail
 *    (SuppressGuestNewTicketNotifications).
 * 2. Guests receive GuestTicketConfirmation — reference number and portal
 *    pointer only, zero attacker-controlled content.
 * 3. Registered requesters (signed-in users) keep the vendor mail.
 *
 * The suppression assertions deliberately run through the REAL notification
 * pipeline (array mailer) instead of Notification::fake(): the fake records
 * queued notifications without dispatching NotificationSending, which would
 * bypass SuppressGuestNewTicketNotifications entirely and make the test
 * pass/fail independently of the defense it claims to pin.
 */
beforeEach(function () {
    Department::firstOrCreate(
        ['name' => 'Contact'],
        ['description' => 'General inquiries and questions', 'is_active' => true],
    );
});

/**
 * Every Symfony Email the real pipeline handed to the array transport.
 *
 * Recipients in this file's transport-level test must avoid the three
 * DropDemoDomainMail-blocked domains (example.com/org/net) or the mail
 * never reaches the transport.
 *
 * @return array<Email>
 */
function arrayTransportEmails(): array
{
    return Mail::getSymfonyTransport()->messages()
        ->map(fn (SentMessage $sent) => $sent->getOriginalMessage())
        ->all();
}

describe('Guest Mail Neutralization', function () {
    it('suppresses the vendor verbatim new-ticket mail and sends only the neutral confirmation', function () {
        post(route('contact.submit'), [
            'name' => 'Relay Bot',
            'email' => 'relay-victim@mailprobe.dev',
            'subject' => 'UNIQUE-SPAM-SUBJECT-TOKEN',
            'message' => 'UNIQUE-SPAM-BODY-TOKEN',
            'form_loaded_at' => now()->subSeconds(30)->timestamp,
        ])->assertRedirect(route('contact'));

        $tickets = Ticket::where('guest_email', 'relay-victim@mailprobe.dev')->get();
        expect($tickets)->toHaveCount(1);
        $reference = $tickets->first()->reference;

        $emails = arrayTransportEmails();

        // Exactly one mail reaches the wire: the neutral confirmation.
        expect($emails)->toHaveCount(1);

        $confirmation = $emails[0];
        expect($confirmation->getSubject())->toBe(__('support.subject_contact_confirmation', ['reference' => $reference]))
            ->and($confirmation->getSubject())->not->toContain('UNIQUE-SPAM-SUBJECT-TOKEN')
            ->and($confirmation->getTo()[0]->getAddress())->toBe('relay-victim@mailprobe.dev');

        // Read the mail by its words, never raw: on the wire the body is
        // quoted-printable, and a soft line break can split a needle.
        $words = RenderedMail::plainText(($confirmation->getHtmlBody() ?? '')."\n".($confirmation->getTextBody() ?? ''));

        expect($words)->toContain($reference)
            ->not->toContain('UNIQUE-SPAM-BODY-TOKEN');
    })->group('smoke');

    it('sends the neutral guest confirmation with the reference', function () {
        Notification::fake();

        post(route('contact.submit'), [
            'name' => 'Real Guest',
            'email' => 'real-guest@example.com',
            'subject' => 'Question about events',
            'message' => 'When is the next event?',
            'form_loaded_at' => now()->subSeconds(30)->timestamp,
        ])->assertRedirect(route('contact'));

        Notification::assertSentOnDemand(
            GuestTicketConfirmation::class,
            function (GuestTicketConfirmation $notification, array $channels, AnonymousNotifiable $notifiable) {
                return $notifiable->routeNotificationFor('mail') === 'real-guest@example.com'
                    && $notification->ticket->guest_email === 'real-guest@example.com';
            },
        );
    });

    it('keeps the vendor new-ticket mail for authenticated requesters', function () {
        Notification::fake();

        $user = User::factory()->create();

        actingAs($user);

        post(route('contact.submit'), [
            'name' => $user->name,
            'email' => $user->email,
            'subject' => 'Auth inquiry',
            'message' => 'I am signed in.',
            'form_loaded_at' => now()->subSeconds(30)->timestamp,
        ])->assertRedirect(route('contact'));

        Notification::assertSentTo(
            $user,
            NewTicketNotification::class,
            fn (NewTicketNotification $notification) => $notification->ticket->subject === 'Auth inquiry',
        );

        Notification::assertNotSentTo(new AnonymousNotifiable, GuestTicketConfirmation::class);
    });

    it('confirmation mail carries no submitter-controlled content', function () {
        Notification::fake();

        post(route('contact.submit'), [
            'name' => 'Content Probe',
            'email' => 'content-probe@example.com',
            'subject' => "UNIQUE-SUBJECT-CHECK-6377 — it's a great offer",
            'message' => "UNIQUE-BODY-CHECK-6377 — buy now, it's cheap: spam.example's deal",
            'form_loaded_at' => now()->subSeconds(30)->timestamp,
        ])->assertRedirect(route('contact'));

        $ticket = Ticket::where('guest_email', 'content-probe@example.com')->firstOrFail();

        Notification::assertSentOnDemand(
            GuestTicketConfirmation::class,
            function (GuestTicketConfirmation $notification) use ($ticket) {
                // The fixture carries apostrophes on purpose: the CSS inliner
                // writes quotes raw, so copy is read by its words, not escaped.
                $words = RenderedMail::plainText($notification->toMail(new AnonymousNotifiable)->render());

                return str_contains($words, $ticket->reference)
                    && ! str_contains($words, 'UNIQUE-SUBJECT-CHECK-6377')
                    && ! str_contains($words, 'UNIQUE-BODY-CHECK-6377');
            },
        );
    });

    it('stores guest contact forensics without a schema payload so the customer view keeps the description', function () {
        post(route('contact.submit'), [
            'name' => 'Schema Check',
            'email' => 'schema-check@example.com',
            'message' => 'I want to read my own message back.',
            'form_loaded_at' => now()->subSeconds(30)->timestamp,
        ])->assertSessionHasNoErrors();

        $ticket = Ticket::where('guest_email', 'schema-check@example.com')->firstOrFail();

        $metadata = $ticket->metadata;
        expect($metadata)->toBeArray()
            ->and($metadata['schema'] ?? null)->toBeNull()
            ->and($metadata['submit_ip'] ?? null)->toBe('127.0.0.1')
            ->and($metadata['form'] ?? null)->toBe('contact_page')
            // No schema key means TicketPayloadRenderer::renderStructured()
            // returns null and the customer ticket view renders the
            // description — the guest can still read their own message.
            ->and(app(TicketPayloadRenderer::class)->renderStructured($ticket))->toBeNull();
    });
});

describe('SuppressGuestNewTicketNotifications Listener', function () {
    it('blocks vendor new-ticket mail to anonymous (guest) notifiables', function () {
        $ticket = Ticket::factory()->create();

        $verdict = (new SuppressGuestNewTicketNotifications)
            ->handle(new NotificationSending(
                new AnonymousNotifiable,
                new NewTicketNotification($ticket),
                'mail',
            ));

        expect($verdict)->toBeFalse();
    });

    it('lets vendor new-ticket mail through to model notifiables (requesters, agents)', function () {
        $user = User::factory()->create();
        $ticket = Ticket::factory()->create();

        $verdict = (new SuppressGuestNewTicketNotifications)
            ->handle(new NotificationSending(
                $user,
                new NewTicketNotification($ticket),
                'mail',
            ));

        expect($verdict)->toBeNull();
    });

    it('ignores every other notification type', function () {
        $ticket = Ticket::factory()->create();

        $guestStatusNotification = new TicketStatusChangedNotification(
            $ticket,
            TicketStatus::Resolved,
            TicketStatus::Open,
        );

        $verdict = (new SuppressGuestNewTicketNotifications)
            ->handle(new NotificationSending(
                new AnonymousNotifiable,
                $guestStatusNotification,
                'mail',
            ));

        expect($verdict)->toBeNull();
    });
});
