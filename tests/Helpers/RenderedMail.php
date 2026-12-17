<?php

namespace Tests\Helpers;

/**
 * Read rendered mail by what a reader sees.
 *
 * Mail rendered through MailMessage::render() or Mailable::render() has been
 * through the CSS inliner, which re-serializes the HTML with DOMDocument. That
 * round trip writes quotes back raw — a host named O'Keefe is in the HTML as
 * O'Keefe — while & < > stay entities. e() spells the same name O&#039;Keefe,
 * so strpos($html, e($text)), expect($html)->toContain(e($text)) and
 * assertSee($text) all miss copy that carries an apostrophe or a quote.
 *
 * Faker puts an apostrophe in about 1.5% of the names it draws (7 of its 473
 * surnames), so such an assertion fails one run in seventy with no change to
 * the code: the nightly of 2026-12-17 stopped on a preheader that named a
 * host who happened to be an O'Keefe. Compare the reader's text instead:
 *
 *   expect(RenderedMail::plainText($html))->toContain($copy)
 *
 * for words, and RenderedMail::decoded($html) for markup that has to keep
 * its tags, such as an anchor. Never e() against rendered mail.
 *
 * Positions come in two kinds and must not be mixed: preheaderPosition()
 * counts bytes of the rendered markup, so it orders only against other
 * strpos() findings in that same markup. To order words, take every position
 * in plainText($html).
 */
final class RenderedMail
{
    /**
     * The opening tag of the hidden inbox-preview slot, as the mail wrapper
     * publishes it (resources/views/vendor/mail/html/message.blade.php).
     * RenderedMailTest holds the two together.
     */
    public const PREHEADER_SLOT = '<div style="display: none; max-height: 0; overflow: hidden; mso-hide: all;">';

    /**
     * The mail's markup with every entity decoded once. Tags stay.
     */
    public static function decoded(string $html): string
    {
        return html_entity_decode($html, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * The words of the mail, in order: tags removed, then every entity decoded.
     *
     * Tags go first. Decoded first, copy that merely looks like a tag — a
     * reader who typed <b> — would be removed with the real ones.
     */
    public static function plainText(string $html): string
    {
        return self::decoded(strip_tags($html));
    }

    /**
     * The inbox-preview text: the text of the hidden slot at the top of the
     * mail, or null when the wrapper rendered no slot.
     */
    public static function preheaderText(string $html): ?string
    {
        $position = strpos($html, self::PREHEADER_SLOT);

        if ($position === false) {
            return null;
        }

        $start = $position + strlen(self::PREHEADER_SLOT);
        $end = strpos($html, '</div>', $start);

        if ($end === false) {
            return null;
        }

        return self::decoded(substr($html, $start, $end - $start));
    }

    /**
     * Where the hidden inbox-preview slot starts in the rendered markup, or
     * null when the wrapper rendered none.
     */
    public static function preheaderPosition(string $html): ?int
    {
        $position = strpos($html, self::PREHEADER_SLOT);

        return $position === false ? null : $position;
    }
}
