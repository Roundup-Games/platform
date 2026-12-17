<?php

use Illuminate\Notifications\Messages\MailMessage;
use Tests\Helpers\RenderedMail;

/**
 * Text a mail can carry that an escaped spelling of it would not match.
 * Each entry is one way e() and the CSS inliner disagree.
 *
 * @return array<string, array{string}>
 */
function renderedMailAwkwardText(): array
{
    return [
        'apostrophe' => ["O'Keefe posted an update"],
        'double quote' => ['He said "ready"'],
        'both quotes' => ["O'Keefe said \"ready\""],
        'ampersand' => ['Snacks & Games'],
        'angle brackets' => ['5 < 6 > 4'],
        'entity lookalike' => ['Ann &amp; Bob &copy;'],
        'brackets and a backslash' => ['a[b]c\\d'],
        'tag lookalike' => ['<b>not bold</b>'],
        'non-Latin' => ['Ünïcödé — «l» Æ'],
    ];
}

function renderMailWithPreheader(string $preheader): string
{
    $mail = new MailMessage;
    $mail->viewData['preheader'] = $preheader;

    return (string) $mail->render();
}

it('reads the inbox-preview text back as it was written', function (string $text) {
    $html = renderMailWithPreheader($text);

    expect(RenderedMail::preheaderText($html))->toBe($text)
        ->and(RenderedMail::preheaderPosition($html))->not->toBeNull()
        // Among the words of the mail too, a tag lookalike included.
        ->and(RenderedMail::plainText($html))->toContain($text);
})->with(renderedMailAwkwardText());

it('finds text that an escaped spelling of it would miss', function () {
    $text = "O'Keefe posted an update";
    $html = renderMailWithPreheader($text);

    // The nightly of 2026-12-17 stopped on this: the preheader held an
    // O'Keefe, the test looked for e()'s spelling of him. Should this line
    // ever fail, the inliner has started escaping quotes. The helper reads
    // that mail just the same; only this record of the defect is outdated.
    expect($html)->not->toContain(e($text))
        ->and(RenderedMail::plainText($html))->toContain($text)
        ->and(RenderedMail::plainText($html))->not->toContain('nobody wrote this');
});

it('reads words the markup split with entities and tags as one piece of text', function () {
    $html = (new MailMessage)
        ->greeting('Snacks & Games')
        ->line('He said "ready" to O\'Keefe')
        ->render();

    $words = RenderedMail::plainText($html);

    expect($words)->toContain('Snacks & Games')
        ->and($words)->toContain('He said "ready" to O\'Keefe');
});

it('places the preview slot ahead of the first heading, both counted in the markup', function () {
    $html = renderMailWithPreheader("O'Keefe posted an update");

    $preheader = RenderedMail::preheaderPosition($html);
    $firstHeading = strpos($html, '<h1');

    expect($preheader)->not->toBeNull()
        ->and($firstHeading)->not->toBeFalse()
        ->and($preheader)->toBeLessThan($firstHeading);
});

it('answers null for a mail that carries no preview text', function () {
    $html = (string) (new MailMessage)->render();

    expect(RenderedMail::preheaderText($html))->toBeNull()
        ->and(RenderedMail::preheaderPosition($html))->toBeNull();
});

it('looks for the preview slot the mail wrapper actually renders', function () {
    $wrapper = (string) file_get_contents(resource_path('views/vendor/mail/html/message.blade.php'));

    expect($wrapper)->toContain(RenderedMail::PREHEADER_SLOT);
});
