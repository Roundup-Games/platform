<?php

use App\Models\User;
use App\Services\Cloudflare\TurnstileClient;
use App\Services\ContactFormGate;
use Escalated\Laravel\Models\Department;
use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Notifications\TicketReplyNotification;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;

/**
 * Post the contact form the way a rendered page does: bot-gate fields
 * present and sane (ContactFormGate::MIN_FORM_AGE_SECONDS time-trap +
 * honeypot absent). Tests that deliberately omit or poison these fields
 * call post() directly instead.
 */
function submitContactForm(array $payload = []): TestResponse
{
    return post(route('contact.submit'), [
        'form_loaded_at' => now()->subSeconds(30)->timestamp,
        ...$payload,
    ]);
}

beforeEach(function () {
    Department::firstOrCreate(
        ['name' => 'Contact'],
        ['description' => 'General inquiries and questions', 'is_active' => true],
    );
});

// ── Guest Submission ───────────────────────────────────

describe('Guest Contact Submission', function () {
    it('creates an Escalated ticket with guest fields on form submission', function () {
        $department = Department::where('name', 'Contact')->first();

        submitContactForm([
            'name' => 'Jane Guest',
            'email' => 'jane@guest.com',
            'subject' => 'Inquiry about events',
            'message' => 'I would like to know about upcoming events.',
        ])
            ->assertRedirect(route('contact'));

        $this->assertDatabaseHas('escalated_tickets', [
            'guest_name' => 'Jane Guest',
            'guest_email' => 'jane@guest.com',
            'subject' => 'Inquiry about events',
            'description' => 'I would like to know about upcoming events.',
            'department_id' => $department?->id,
        ]);

        $ticket = Ticket::where('guest_email', 'jane@guest.com')->first();
        expect($ticket)->not->toBeNull();
        expect($ticket->guest_token)->not->toBeNull();
        expect($ticket->isGuest())->toBeTrue();
    })->group('smoke');

    it('assigns the ticket to the Contact department', function () {
        $department = Department::where('name', 'Contact')->first();

        submitContactForm([
            'name' => 'Dept Checker',
            'email' => 'dept@example.com',
            'message' => 'Department test.',
        ]);

        $ticket = Ticket::where('guest_email', 'dept@example.com')->first();
        expect($ticket)->not->toBeNull();
        expect($ticket->department_id)->toBe($department?->id);
    });

    it('defaults subject to General Inquiry when omitted', function () {
        submitContactForm([
            'name' => 'No Subject',
            'email' => 'nosubject@example.com',
            'message' => 'Just saying hi.',
        ]);

        $this->assertDatabaseHas('escalated_tickets', [
            'guest_email' => 'nosubject@example.com',
            'subject' => 'General Inquiry',
        ]);
    });

    it('sets ticket status to open', function () {
        submitContactForm([
            'name' => 'Status Check',
            'email' => 'status@example.com',
            'message' => 'Check status.',
        ]);

        $ticket = Ticket::where('guest_email', 'status@example.com')->first();
        expect($ticket->status->value)->toBe('open');
    });

    it('generates a ticket reference', function () {
        submitContactForm([
            'name' => 'Ref Check',
            'email' => 'ref@example.com',
            'message' => 'Reference test.',
        ]);

        $ticket = Ticket::where('guest_email', 'ref@example.com')->first();
        expect($ticket->reference)->not->toBeNull();
        expect($ticket->reference)->toMatch('/^ESC-\d+$/');
    });
});

// ── Authenticated Submission ───────────────────────────

describe('Authenticated Contact Submission', function () {
    it('creates a ticket with requester relationship for logged-in user', function () {
        $user = User::factory()->create();
        $department = Department::where('name', 'Contact')->first();

        actingAs($user);

        submitContactForm([
            'name' => $user->name,
            'email' => $user->email,
            'subject' => 'Auth inquiry',
            'message' => 'I am logged in.',
        ])
            ->assertRedirect(route('contact'));

        $this->assertDatabaseHas('escalated_tickets', [
            'requester_type' => (new User)->getMorphClass(),
            'requester_id' => $user->id,
            'subject' => 'Auth inquiry',
            'description' => 'I am logged in.',
            'department_id' => $department?->id,
        ]);

        $ticket = Ticket::where('requester_type', (new User)->getMorphClass())
            ->where('requester_id', $user->id)
            ->first();

        expect($ticket)->not->toBeNull();
        expect($ticket->isGuest())->toBeFalse();
    });
});

// ── Validation ─────────────────────────────────────────

describe('Contact Form Validation', function () {
    it('requires name, email, and message', function () {
        post(route('contact.submit'), [])
            ->assertSessionHasErrors(['name', 'email', 'message']);
    });

    it('validates email format', function () {
        post(route('contact.submit'), [
            'name' => 'Bad Email',
            'email' => 'not-valid-email',
            'message' => 'Test',
        ])
            ->assertSessionHasErrors(['email']);
    });

    it('validates max length for name', function () {
        post(route('contact.submit'), [
            'name' => str_repeat('a', 256),
            'email' => 'test@example.com',
            'message' => 'Test message.',
        ])
            ->assertSessionHasErrors(['name']);
    });

    it('validates max length for message', function () {
        post(route('contact.submit'), [
            'name' => 'Test',
            'email' => 'test@example.com',
            'message' => str_repeat('a', 5001),
        ])
            ->assertSessionHasErrors(['message']);
    });

    it('stores a ticket instead of 500ing when input carries invalid UTF-8', function () {
        // Incident 2026-11-11: a lone UTF-16 surrogate passed `string`/`max`
        // validation and Postgres rejected the insert (SQLSTATE 22021).
        // ScrubInvalidUtf8 now cleans the input before it reaches validation.
        submitContactForm([
            'name' => "Broken \xED\xA0\xBD Name",
            'email' => 'utf8@example.com',
            'message' => "Please help \xED\xA0\xBD thanks",
        ])
            ->assertRedirect(route('contact'))
            ->assertSessionHasNoErrors();

        $ticket = Ticket::where('guest_email', 'utf8@example.com')->first();
        expect($ticket)->not->toBeNull()
            ->and(mb_check_encoding((string) $ticket->guest_name, 'UTF-8'))->toBeTrue()
            ->and(mb_check_encoding((string) $ticket->description, 'UTF-8'))->toBeTrue();
    });
});

// ── Success Feedback ───────────────────────────────────

describe('Contact Form Success', function () {
    it('redirects back with success flash message', function () {
        post(route('contact.submit'), [
            'name' => 'Flash Check',
            'email' => 'flash@example.com',
            'message' => 'Flash test.',
        ])
            ->assertRedirect(route('contact'))
            ->assertSessionHas('success');

        // Follow redirect to verify message is displayed
        get(route('contact'))
            ->assertOk()
            ->assertSee(__('common.content_thank_you_for_your_message'));
    });
});

// ── Bot Protection ─────────────────────────────────

describe('Contact Form Bot Protection', function () {
    it('silently drops submissions that fill the honeypot field', function () {
        submitContactForm([
            'name' => 'Bot Bot',
            'email' => 'bot@example.com',
            'message' => 'Buy my product.',
            'website' => 'http://spam.example',
        ])
            ->assertRedirect(route('contact'))
            ->assertSessionHas('success');

        expect(Ticket::where('guest_email', 'bot@example.com')->exists())->toBeFalse();
    })->group('smoke');

    it('silently drops submissions younger than the rendered form', function () {
        submitContactForm([
            'name' => 'Fast Bot',
            'email' => 'fastbot@example.com',
            'message' => 'Scripted POST.',
            'form_loaded_at' => now()->timestamp,
        ])
            ->assertRedirect(route('contact'))
            ->assertSessionHas('success');

        expect(Ticket::where('guest_email', 'fastbot@example.com')->exists())->toBeFalse();
    });

    it('silently drops submissions without the time-trap field', function () {
        post(route('contact.submit'), [
            'name' => 'Bare Bot',
            'email' => 'barebot@example.com',
            'message' => 'No timestamp.',
        ])
            ->assertRedirect(route('contact'))
            ->assertSessionHas('success');

        expect(Ticket::where('guest_email', 'barebot@example.com')->exists())->toBeFalse();
    });

    it('silently drops submissions with a future time-trap timestamp', function () {
        submitContactForm([
            'name' => 'Time Traveller',
            'email' => 'future@example.com',
            'message' => 'Loaded tomorrow.',
            'form_loaded_at' => now()->addMinutes(5)->timestamp,
        ])
            ->assertRedirect(route('contact'))
            ->assertSessionHas('success');

        expect(Ticket::where('guest_email', 'future@example.com')->exists())->toBeFalse();
    });

    it('accepts a real-human-shaped form age', function () {
        submitContactForm([
            'name' => 'Human Check',
            'email' => 'human@example.com',
            'message' => 'Typed slowly.',
            'form_loaded_at' => now()->subSeconds(ContactFormGate::MIN_FORM_AGE_SECONDS)->timestamp,
        ])
            ->assertRedirect(route('contact'))
            ->assertSessionHasNoErrors();

        expect(Ticket::where('guest_email', 'human@example.com')->exists())->toBeTrue();
    });

    it('limits submissions per email address regardless of IP', function () {
        $payload = fn (string $message) => [
            'name' => 'Volume Bot',
            'email' => 'volume@example.com',
            'message' => $message,
        ];

        foreach (['one', 'two', 'three'] as $message) {
            submitContactForm($payload($message))->assertSessionHasNoErrors();
        }

        submitContactForm($payload('four'))
            ->assertSessionHasErrors(['form']);

        expect(Ticket::where('guest_email', 'volume@example.com')->count())->toBe(3);
    });

    it('counts the dot and tag variants of one gmail inbox against the same limit', function () {
        $payload = fn (string $email) => [
            'name' => 'Alias Bot',
            'email' => $email,
            'message' => 'The same inbox, spelled three ways.',
        ];

        foreach (['volume.bot@gmail.com', 'volumebot+offers@gmail.com', 'Volume.Bot+news@googlemail.com'] as $alias) {
            submitContactForm($payload($alias))->assertSessionHasNoErrors();
        }

        submitContactForm($payload('volumebot@gmail.com'))
            ->assertSessionHasErrors(['form']);

        expect(Ticket::where('guest_name', 'Alias Bot')->count())->toBe(3);
    });

    it('does not let a rejected bot attempt consume a legitimate budget', function () {
        $payload = [
            'name' => 'Honeypot Volume',
            'email' => 'honeypot-volume@example.com',
            'message' => 'First attempt fills the honeypot.',
            'website' => 'http://spam.example',
        ];

        submitContactForm($payload)->assertSessionHas('success');

        // The honeypot drop must not count against the per-email limiter.
        submitContactForm([
            'name' => 'Legit Sender',
            'email' => 'honeypot-volume@example.com',
            'message' => 'Genuine message after a bot used the same address.',
        ])->assertSessionHasNoErrors();

        expect(Ticket::where('guest_email', 'honeypot-volume@example.com')->where('guest_name', 'Legit Sender')->exists())->toBeTrue();
    });

    it('records submission forensics in flat ticket metadata', function () {
        submitContactForm([
            'name' => 'Forensics Check',
            'email' => 'forensics@example.com',
            'message' => 'Where did this come from?',
        ]);

        $this->assertDatabaseHas('escalated_tickets', [
            'guest_email' => 'forensics@example.com',
            'metadata->form' => 'contact_page',
            'metadata->submit_ip' => '127.0.0.1',
        ]);
    });

    it('renders the time-trap and honeypot fields on the contact page', function () {
        get(route('contact'))
            ->assertOk()
            ->assertSee('name="form_loaded_at"', false)
            ->assertSee('name="website"', false);
    });
});

// ── Turnstile ──────────────────────────────

describe('Contact Form Turnstile', function () {
    function enableTurnstile(): void
    {
        config([
            'services.turnstile.enabled' => true,
            'services.turnstile.site_key' => 'test-site-key',
            'services.turnstile.secret' => 'test-secret',
        ]);
    }

    /** Verify the fake was hit at the configured siteverify endpoint. */
    function assertVerifyHit(callable $expectations): void
    {
        Http::assertSent(function ($request) use ($expectations) {
            if ($request->url() !== config('services.turnstile.verify_url')) {
                return false;
            }

            $expectations($request);

            return true;
        });
    }

    it('is off in the suite whatever the developer\'s .env holds', function () {
        // phpunit.xml pins services.turnstile.enabled off. A .env with real
        // keys must not reach the suite: every submission would be refused.
        expect(app(TurnstileClient::class)->isEnabled())->toBeFalse();

        submitContactForm([
            'name' => 'No Turnstile',
            'email' => 'no-turnstile@example.com',
            'message' => 'Turnstile is dormant.',
        ])->assertSessionHasNoErrors();

        expect(Ticket::where('guest_email', 'no-turnstile@example.com')->exists())->toBeTrue();
    });

    it('is off while the switch is off, even with both keys set', function () {
        enableTurnstile();
        config(['services.turnstile.enabled' => false]);
        Http::fake();

        submitContactForm([
            'name' => 'Switched Off',
            'email' => 'switched-off@example.com',
            'message' => 'Cloudflare is down; the honeypot still stands.',
        ])->assertSessionHasNoErrors();

        Http::assertNothingSent();
        expect(Ticket::where('guest_email', 'switched-off@example.com')->exists())->toBeTrue();
    });

    it('accepts a submission with a valid token when configured', function () {
        enableTurnstile();
        Http::fake([config('services.turnstile.verify_url') => Http::response(['success' => true])]);

        submitContactForm([
            'name' => 'Turnstile Pass',
            'email' => 'turnstile-pass@example.com',
            'message' => 'Verified human.',
            'cf-turnstile-response' => 'valid-token',
        ])->assertSessionHasNoErrors();

        expect(Ticket::where('guest_email', 'turnstile-pass@example.com')->exists())->toBeTrue();

        assertVerifyHit(fn ($request) => expect($request['secret'])->toBe('test-secret')
            ->and($request['response'])->toBe('valid-token'));
    });

    it('rejects a submission with a failed verdict and creates no ticket', function () {
        enableTurnstile();
        Http::fake([config('services.turnstile.verify_url') => Http::response(['success' => false, 'error-codes' => ['invalid-input-response']])]);

        submitContactForm([
            'name' => 'Turnstile Fail',
            'email' => 'turnstile-fail@example.com',
            'message' => 'Bad token.',
            'cf-turnstile-response' => 'stolen-token',
        ])
            ->assertSessionHasErrors(['form']);

        expect(Ticket::where('guest_email', 'turnstile-fail@example.com')->exists())->toBeFalse();
    })->group('smoke');

    it('rejects a submission with a missing token without calling the API', function () {
        enableTurnstile();
        Http::fake();

        submitContactForm([
            'name' => 'Turnstile Missing',
            'email' => 'turnstile-missing@example.com',
            'message' => 'No token at all.',
        ])
            ->assertSessionHasErrors(['form']);

        Http::assertNothingSent();
        expect(Ticket::where('guest_email', 'turnstile-missing@example.com')->exists())->toBeFalse();
    });

    it('fails closed when the siteverify API is unreachable', function () {
        enableTurnstile();
        Http::fake([config('services.turnstile.verify_url') => fn () => throw new ConnectionException('connection refused')]);

        submitContactForm([
            'name' => 'Turnstile Down',
            'email' => 'turnstile-down@example.com',
            'message' => 'CF is down.',
            'cf-turnstile-response' => 'any-token',
        ])
            ->assertSessionHasErrors(['form']);

        expect(Ticket::where('guest_email', 'turnstile-down@example.com')->exists())->toBeFalse();
    });

    it('renders the widget and script on the contact page when configured', function () {
        enableTurnstile();

        get(route('contact'))
            ->assertOk()
            ->assertSee('cf-turnstile', false)
            ->assertSee('test-site-key', false)
            ->assertSee('https://challenges.cloudflare.com/turnstile/v0/api.js', false);
    });
});

// ── Reply Notification ─────────────────────────────────

describe('Reply Notification', function () {
    it('notifies authenticated requester when agent replies', function () {
        Notification::fake();

        $user = User::factory()->create();
        $agent = User::factory()->create();

        actingAs($user);

        submitContactForm([
            'name' => $user->name,
            'email' => $user->email,
            'message' => 'Reply notification test.',
        ]);

        $ticket = Ticket::where('requester_type', (new User)->getMorphClass())
            ->where('requester_id', $user->id)
            ->first();

        // Simulate agent adding a reply via Ticket::addReply
        $ticket->addReply($agent, 'This is an agent reply.');

        Notification::assertSentTo(
            $user,
            TicketReplyNotification::class,
            function ($notification) use ($ticket) {
                return $notification->reply->ticket_id === $ticket->id;
            },
        );
    });
});
