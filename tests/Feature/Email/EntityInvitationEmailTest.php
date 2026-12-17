<?php

use App\Mail\EntityInvitationEmail;
use App\Models\Game;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\App;
use Tests\Helpers\RenderedMail;

// ═══════════════════════════════════════════════════════════
// Guest invitation mail — structural rendering pins (M081
// sixth-pass review): the first-impression mail carries the
// wrapper-identical hidden preheader, placed BEFORE the brand
// header (the published mail::message override renders it as the
// first row of the header slot), and renders in the invited-to
// entity's language, not the queue default.
// ═══════════════════════════════════════════════════════════

it('renders the guest invitation with the hidden preheader ahead of the brand header', function () {
    // A name with an apostrophe: the one special character a real game name
    // carries that separates the text a reader sees from an escaped spelling
    // of it (RenderedMail).
    $game = Game::factory()->make(['name' => ['en' => "Alice's Citadel", 'de' => 'Die Bernstein-Zitadelle']]);
    $host = User::factory()->make(['name' => 'Hosty McHost']);

    $mail = new EntityInvitationEmail(
        entityType: 'game',
        entityName: "Alice's Citadel",
        entityDateTime: Carbon::parse('+7 days 18:00'),
        entityLocation: 'The Rusty Tankard',
        inviterName: $host->name,
        inviteeEmail: 'guest@example.com',
        signupUrl: 'https://roundup.test/signup',
    );

    $html = (string) $mail->render();

    $preheader = __('emails.preheader_entity_invitation', ['entity' => "Alice's Citadel"], 'en');
    // Positions are all counted in the rendered markup: the slot, the brand
    // header row and the first heading.
    $preheaderPos = RenderedMail::preheaderPosition($html);
    $brandHeaderPos = strpos($html, 'td class="header"');
    $headingPos = strpos($html, '<h1');

    expect(RenderedMail::preheaderText($html))->toBe($preheader, 'rendered invitation mail does not carry the preheader text in its hidden preview slot')
        // The whole heading, apostrophe included — a fragment used to stand
        // in for it because e() does not spell an apostrophe the way mail does.
        ->and(RenderedMail::plainText($html))->toContain(__('emails.content_you_re_invited_to_a_game', [], 'en'))
        ->and($preheaderPos)->not->toBeNull()
        ->and($brandHeaderPos)->not->toBeFalse('rendered invitation mail does not contain the brand header row')
        ->and($headingPos)->not->toBeFalse('rendered invitation mail does not contain the heading')
        ->and($preheaderPos)->toBeLessThan($brandHeaderPos, 'preheader must render before the brand header row (hidden inbox-preview slot)')
        ->and($preheaderPos)->toBeLessThan($headingPos, 'preheader must render before the heading (hidden inbox-preview slot)');
});

it('renders the preheader in the invited-to entity\'s language', function () {
    App::setLocale('en');

    $mail = new EntityInvitationEmail(
        entityType: 'game',
        entityName: 'Die Bernstein-Zitadelle',
        entityDateTime: null,
        entityLocation: null,
        inviterName: 'Hosty McHost',
        inviteeEmail: 'guest@example.com',
        signupUrl: 'https://roundup.test/signup',
        entityLanguage: 'de',
    );

    $html = (string) $mail->render();

    $preheader = __('emails.preheader_entity_invitation', ['entity' => 'Die Bernstein-Zitadelle'], 'de');
    expect(RenderedMail::plainText($html))
        ->toContain($preheader)
        ->not->toContain(__('emails.preheader_entity_invitation', ['entity' => 'Die Bernstein-Zitadelle'], 'en'));
});
