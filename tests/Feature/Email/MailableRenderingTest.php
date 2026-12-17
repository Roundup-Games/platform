<?php

use App\Mail\WelcomeEmail;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\User;
use App\Notifications\EventRegistrationConfirmed;
use Tests\Helpers\RenderedMail;

describe('WelcomeEmail', function () {
    test('welcome email renders with correct content and locale-prefixed URLs', function () {
        app()->setLocale('en');
        // A name with an apostrophe: rendered mail writes it raw, so the
        // assertion reads the mail's words rather than an escaped spelling
        // of them (Tests\Helpers\RenderedMail).
        $user = User::factory()->create(['name' => "Sinead O'Keefe"]);
        $rendered = (new WelcomeEmail($user))->render();

        expect(RenderedMail::plainText($rendered))
            ->toContain(__('events.content_welcome_to_roundup_games', ['brand' => config('company.display_name')], 'en'))
            ->toContain(__('common.field_hey_name', ['name' => $user->name], 'en'))
            ->toContain(__('notifications.action_complete_your_profile', [], 'en'));
        expect($rendered)->toContain('/en/onboarding');
    });
});

describe('EventRegistrationConfirmed notification', function () {
    test('registration confirmation mail renders with event details, locale-prefixed URLs, and unsubscribe link', function () {
        app()->setLocale('en');
        $user = User::factory()->create(['name' => 'Bob']);
        $event = Event::factory()->create([
            'name' => 'Summer Open',
            'start_date' => now()->addWeeks(2)->toDateString(),
            'end_date' => now()->addWeeks(2)->addDays(2)->toDateString(),
            'venue_name' => 'Convention Center',
        ]);
        $registration = EventRegistration::factory()->confirmed()->create([
            'user_id' => $user->id,
            'event_id' => $event->id,
        ]);

        $message = (new EventRegistrationConfirmed($registration))->toMail($user);

        expect($message->subject)->toContain('Event Registration Confirmed');
        expect($message->subject)->toContain('Summer Open');

        $rendered = $message->render()->toHtml();
        expect($rendered)->toContain('Summer Open');
        expect($rendered)->toContain('Convention Center');
        // Since M081/S08 the CTA is wrapped in the signed read-marker, so the
        // event path travels URL-encoded inside the redirect param.
        expect($rendered)->toContain('/notifications/read-marker/');
        expect($rendered)->toContain('redirect=%2Fen%2Fevents%2F');
        expect($rendered)->toContain('notifications/unsubscribe');
    });
});
