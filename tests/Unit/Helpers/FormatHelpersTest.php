<?php

use Carbon\Carbon;
use Illuminate\Support\Facades\App;

beforeEach(function () {
    // Reset to a known state before each test
    App::setLocale('en');
});

// R089: format_date renders the instant on the VIEWER's wall clock (guest
// fallback Europe/Berlin). Fixtures therefore construct their Carbon IN
// that zone so the literal expectations below pin the LOCALE FORMATTING,
// not the timezone math (tz-explicit per K004).
const VIEWER_TZ = 'Europe/Berlin';

describe('format_date — locale-aware', function () {
    it('format_date returns locale-specific date format', function (string $locale, string $type, string $dateInput, string $expected) {
        if ($locale !== 'en') {
            App::setLocale($locale);
        }
        $date = Carbon::createFromFormat('Y-m-d H:i:s', $dateInput, VIEWER_TZ);
        expect(format_date($date, $type))->toBe($expected);
    })->with([
        // English locale
        ['en', 'date',          '2026-04-14 00:00:00', 'Apr 14, 2026'],
        ['en', 'short_date',    '2026-04-14 00:00:00', 'Apr 14'],
        ['en', 'datetime',      '2026-04-14 14:30:00', 'Apr 14, 2026 at 2:30 PM'],
        ['en', 'weekday_datetime', '2026-04-14 14:30:00', 'Tue, Apr 14, 14:30'],
        ['en', 'short_month_day', '2026-04-14 00:00:00', 'Apr 14, 2026'],
        // German locale
        ['de', 'date',          '2026-04-14 00:00:00', '14. April 2026'],
        ['de', 'short_date',    '2026-04-14 00:00:00', '14. Apr'],
        ['de', 'datetime',      '2026-04-14 14:30:00', '14. April 2026, 14:30'],
        ['de', 'weekday_datetime', '2026-04-14 14:30:00', 'Di., 14. Apr, 14:30'],
        ['de', 'short_month_day', '2026-04-14 00:00:00', '14. April 2026'],
    ]);

    it('format_date defaults to date type', function (string $locale, string $expected) {
        if ($locale !== 'en') {
            App::setLocale($locale);
        }
        $date = Carbon::create(2026, 4, 14, 0, 0, 0, VIEWER_TZ);
        expect(format_date($date))->toBe($expected);
    })->with([
        ['en', 'Apr 14, 2026'],
        ['de', '14. April 2026'],
    ]);
});

describe('format_date — Edge cases', function () {
    test('format_date returns empty string for null date', function () {
        expect(format_date(null))->toBe('');
    });

    test('format_date handles single-digit day', function () {
        $date = Carbon::create(2026, 1, 5, 0, 0, 0, VIEWER_TZ);
        expect(format_date($date, 'date'))->toBe('Jan 5, 2026');
    });

    test('format_date handles midnight time in datetime', function () {
        $date = Carbon::create(2026, 12, 25, 0, 0, 0, VIEWER_TZ);
        expect(format_date($date, 'datetime'))->toBe('Dec 25, 2026 at 12:00 AM');
    });
});

describe('format_currency — the platform\'s currency, written the locale\'s way', function () {
    it('format_currency writes the amount in the platform\'s currency, the way the locale writes figures', function (string $locale, int $amount, bool $inCents, string $expected) {
        if ($locale !== 'en') {
            App::setLocale($locale);
        }

        // A dataset is built before the application of any test exists, so a
        // translated label is resolved here, not written into the dataset.
        $expected = str_starts_with($expected, 'common.')
            ? __($expected, [], $locale)
            : $expected;

        expect(format_currency($amount, $inCents))->toBe($expected);
    })->with([
        // English: the sign before the amount, a point as the decimal mark.
        'en, cents' => ['en', 500, true, '€5.00'],
        'en, whole units' => ['en', 5, false, '€5.00'],
        'en, free' => ['en', 0, true, 'common.price_free'],
        'en, free, whole units' => ['en', 0, false, 'common.price_free'],
        'en, a small amount' => ['en', 99, true, '€0.99'],
        'en, thousands' => ['en', 123456, true, '€1,234.56'],
        // German: the sign after the amount, a comma as the decimal mark.
        'de, cents' => ['de', 500, true, '5,00 €'],
        'de, whole units' => ['de', 5, false, '5,00 €'],
        'de, free' => ['de', 0, true, 'common.price_free'],
        'de, free, whole units' => ['de', 0, false, 'common.price_free'],
        'de, a small amount' => ['de', 99, true, '0,99 €'],
        'de, thousands' => ['de', 123456, true, '1.234,56 €'],
    ]);

    it('format_currency shows the same amount in the same currency to an English and a German reader', function () {
        // The platform charges in euros. An English page used to show the same
        // amount in dollars, because the sign followed the reader's language.
        expect(format_currency(950))->toBe('€9.50');

        App::setLocale('de');

        expect(format_currency(950))->toBe('9,50 €');
    });

    it('format_currency takes its currency from the one setting the platform charges in', function () {
        config(['cashier.currency' => 'CHF']);

        expect(currency_symbol())->toBe('CHF')
            ->and(format_currency(500))->toBe('CHF 5.00');

        App::setLocale('de');

        expect(format_currency(500))->toBe('5,00 CHF');
    });

    it('format_currency keeps a cent and a round amount', function () {
        expect(format_currency(1, true))->toBe('€0.01')
            ->and(format_currency(1000, true))->toBe('€10.00');
    });
});

describe('currency — the platform\'s default', function () {
    it('is the euro: every amount on the platform is in euros unless the setting says otherwise', function () {
        expect(config('cashier.currency'))->toBe('EUR')
            ->and(currency_symbol())->toBe('€');
    });

    it('stays the euro when the setting is empty, missing or written in lower case', function (mixed $setting) {
        config(['cashier.currency' => $setting]);

        expect(currency_code())->toBe('EUR')
            ->and(currency_symbol())->toBe('€');
    })->with([
        'empty' => [''],
        'missing' => [null],
        'lower case' => ['eur'],
    ]);
});

describe('to_string_id — identifier coercion', function () {
    test('it coerces a UUID string unchanged', function () {
        expect(to_string_id('550e8400-e29b-41d4-a716-446655440000'))
            ->toBe('550e8400-e29b-41d4-a716-446655440000');
    });

    test('it coerces an integer to its string form', function () {
        expect(to_string_id(42))->toBe('42');
        expect(to_string_id(0))->toBe('0');
    });

    test('it coerces a numeric string unchanged', function () {
        expect(to_string_id('99'))->toBe('99');
    });

    test('it returns empty string for non-identifier values', function () {
        foreach ([null, true, false, 3.14, [1, 2], new stdClass] as $input) {
            expect(to_string_id($input))->toBe('');
        }
    });
});

describe('safe_url — href sanitization', function () {
    it('returns http(s) URLs unchanged', function (string $url) {
        expect(safe_url($url))->toBe($url);
    })->with([
        'http' => ['http://example.com'],
        'https' => ['https://example.com/path?q=1'],
        'https uppercase scheme' => ['HTTPS://example.com'],
    ]);

    it('returns null for dangerous and non-http schemes', function (string $url) {
        expect(safe_url($url))->toBeNull();
    })->with([
        'javascript' => ['javascript:alert(1)'],
        'mixed-case javascript' => ['JaVaScRiPt:alert(1)'],
        'data' => ['data:text/html,<script>alert(1)</script>'],
        'ftp' => ['ftp://example.com'],
        'protocol-relative' => ['//example.com'],
        'bare domain' => ['example.com'],
    ]);

    test('it returns null for a null input (nullable-column safe)', function () {
        expect(safe_url(null))->toBeNull();
    });
});
