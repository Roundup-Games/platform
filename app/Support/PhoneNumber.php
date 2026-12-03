<?php

namespace App\Support;

use InvalidArgumentException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberType;
use libphonenumber\PhoneNumberUtil;
use Propaganistas\LaravelPhone\PhoneNumber as LibraryPhoneNumber;
use Throwable;

/**
 * The one door into libphonenumber (D364): propaganistas/laravel-phone on
 * giggsey/libphonenumber-for-php-lite. No business logic lives here — a
 * caller decides what a null means for its form.
 *
 * Storage is E.164 (+49301234567). This class turns what a visitor types
 * into that form, and E.164 back into something a visitor can read. Germany
 * is the region assumed for input without a country code; input that carries
 * its own country code (+43 …, +41 …) is read on its own terms, so foreign
 * numbers are accepted with DE as the default.
 */
final class PhoneNumber
{
    /** The region assumed for input without a country code (D364). */
    public const DEFAULT_COUNTRY = 'DE';

    /**
     * E.164 form of $input, or null when it is not a valid phone number.
     *
     * '0151 23456789', '+49 151 23456789', '0049 151 23456789' and
     * '+49 (0)30 1234567' all resolve to the same stored value as their
     * national form. Null, empty and whitespace-only input yields null.
     *
     * Input that mixes digits with letters is refused: libphonenumber reads
     * letters as keypad digits ('030-abc' parses as +49 30 222), which would
     * store a valid-looking number the organizer never typed. A trailing
     * extension marker is dropped, as the library itself drops it.
     */
    public static function normalize(?string $input, string $defaultCountry = self::DEFAULT_COUNTRY): ?string
    {
        $input = $input === null ? null : trim($input);

        if ($input === null || $input === '') {
            return null;
        }

        $input = preg_replace('/\s*(?:x|ext\.?)\s*\d*\s*$/i', '', $input) ?? $input;

        if ($input === '' || preg_match('/\p{L}/u', $input) === 1) {
            return null;
        }

        try {
            $number = new LibraryPhoneNumber($input, $defaultCountry);

            return $number->isValid() ? $number->formatE164() : null;
        } catch (Throwable) {
            // The library throws NumberParseException for text it cannot read
            // ('abc', an unknown country code, a too-long string). Either way
            // the value is not a phone number — never an exception for a form.
            return null;
        }
    }

    /** Whether normalize() returns a number for this input. */
    public static function isValid(?string $input, string $defaultCountry = self::DEFAULT_COUNTRY): bool
    {
        return self::normalize($input, $defaultCountry) !== null;
    }

    /**
     * Readable form for a viewer: national for German numbers (030 1234567),
     * international for every other country (+43 1 234567). Null when the
     * value is not a number, so a caller can fall back instead of printing
     * a raw string.
     *
     * $locale is accepted for call-site symmetry (a model passes its viewer
     * locale through); libphonenumber formats by the number's own region, so
     * the locale does not change the output.
     */
    public static function format(?string $e164, ?string $locale = null): ?string
    {
        $normalized = self::normalize($e164);

        if ($normalized === null) {
            return null;
        }

        $number = new LibraryPhoneNumber($normalized);

        return $number->getCountry() === self::DEFAULT_COUNTRY
            ? $number->formatNational()
            : $number->formatInternational();
    }

    /**
     * A libphonenumber example number in national form, for placeholders:
     * example('DE') is a German mobile number written the way a German
     * visitor would type it. '' when the library has no example for the
     * region and type — a placeholder never breaks a form.
     *
     * @throws InvalidArgumentException when $type names no phone number type
     */
    public static function example(string $country = self::DEFAULT_COUNTRY, string $type = 'mobile'): string
    {
        $util = PhoneNumberUtil::getInstance();
        $region = mb_strtoupper($country);

        $example = $util->getExampleNumberForType($region, self::resolveType($type))
            ?? $util->getExampleNumber($region);

        return $example === null ? '' : $util->format($example, PhoneNumberFormat::NATIONAL);
    }

    private static function resolveType(string $type): PhoneNumberType
    {
        $name = mb_strtoupper($type);

        foreach (PhoneNumberType::cases() as $case) {
            if ($case->name === $name) {
                return $case;
            }
        }

        throw new InvalidArgumentException(sprintf('"%s" is not a phone number type (use a libphonenumber\PhoneNumberType case name such as "mobile" or "fixed_line").', $type));
    }
}
