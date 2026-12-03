<?php

namespace App\Services;

use App\Dto\AreaHint;
use App\Models\City;
use App\Support\Country;
use Illuminate\Database\Eloquent\Collection;
use Symfony\Component\Intl\Exception\MissingResourceException;
use Symfony\Component\Intl\Timezones;

/**
 * What a member arriving at the area screen is offered (D353, R007).
 *
 * Three inputs, all explicit — nothing here reads the request, the session
 * or a component — so the hint is a pure function of what it is handed and
 * is testable without either:
 *
 *  - a device cell: the geohash-5 cell the browser reduced a real device
 *    fix to (guest-location.js). This is the ONLY input that yields a
 *    suggested hub, and it goes through CityRegistryService::resolveForCell()
 *    alone. A typed browse city never reaches this service as a cell
 *    (getGuestCell() answers null for it), so it is never a suggestion.
 *  - a country code: ISO alpha-3 (the CF-IPCountry header, upgraded). It
 *    ranks the member's own country first; it never names a hub on its own.
 *  - a timezone: the member's IANA identifier (users.timezone, captured by
 *    the beacon). Used the same way, only when no country is known.
 *
 * The ranked list is: featured first, then members_count descending (rows
 * without a count last), then the hint's own country first, then by name,
 * limited to eight. Hidden hubs are on no public surface.
 */
class HomeAreaHint
{
    /** A device cell resolved to a hub. */
    public const SOURCE_DEVICE_CELL = 'device_cell';

    /** A country came from the request; it ranked the list. */
    public const SOURCE_IP_COUNTRY = 'ip_country';

    /** Only the timezone was known; its country ranked the list. */
    public const SOURCE_TIMEZONE = 'timezone';

    /** How many hubs the list offers. */
    public const HUB_LIMIT = 8;

    /**
     * `D` pins `$` to the very end of the value: without it PCRE also lets
     * `$` match before a trailing newline, and "u33d9\n" — six characters —
     * would pass for a cell.
     */
    private const CELL_PATTERN = '/^[0-9bcdefghjkmnpqrstuvwxyz]{5}$/D';

    public function __construct(
        private readonly CityRegistryService $registry,
    ) {}

    /**
     * @param  string|null  $deviceCell  a geohash-5 cell, or null when the device reported none
     * @param  string|null  $countryCode  ISO alpha-2 or alpha-3, or null; anything unknown is treated as absent
     * @param  string|null  $timezone  an IANA identifier, or null; anything unknown is treated as absent
     */
    public function resolve(?string $deviceCell, ?string $countryCode, ?string $timezone): AreaHint
    {
        $suggested = null;
        $cell = self::cellOrNull($deviceCell);

        if ($cell !== null) {
            $city = $this->registry->resolveForCell($cell);

            $suggested = $city !== null && ! $city->hidden ? $city : null;
        }

        $country = self::country($countryCode);
        $countries = self::countryCodes($country, $timezone);

        $source = match (true) {
            $suggested !== null => self::SOURCE_DEVICE_CELL,
            $country !== null => self::SOURCE_IP_COUNTRY,
            $countries !== [] => self::SOURCE_TIMEZONE,
            default => null,
        };

        return new AreaHint($suggested, $this->rankedHubs($countries), $source, $countries);
    }

    /**
     * Whether a value is a geohash-5 cell: exactly five characters of the
     * base-32 alphabet (no a, i, l, o), lower case, and nothing else — not
     * even a trailing newline. Anything else is not a cell, is never looked
     * up and never spends the rate-limit budget.
     */
    public static function isValidCell(string $cell): bool
    {
        return preg_match(self::CELL_PATTERN, $cell) === 1;
    }

    /** The cell when it is one, else null: an absent or malformed value is no input. */
    private static function cellOrNull(?string $cell): ?string
    {
        return $cell !== null && self::isValidCell($cell) ? $cell : null;
    }

    /**
     * A country code as the registry stores it (ISO alpha-3), or null when
     * the value is absent or not a country.
     */
    public static function country(?string $code): ?string
    {
        $code = Country::upgradeToAlpha3($code);

        return $code !== null && Country::isValid($code) ? $code : null;
    }

    /**
     * The countries the hint places the member in, strongest input first:
     * the country code alone when it is known, else the country of the
     * timezone, else nothing. The member's own hubs rank first among these.
     *
     * @return list<string> ISO alpha-3 codes
     */
    public static function countryCodes(?string $countryCode, ?string $timezone): array
    {
        $country = self::country($countryCode);

        if ($country !== null) {
            return [$country];
        }

        if ($timezone === null || $timezone === '' || ! Timezones::exists($timezone)) {
            return [];
        }

        try {
            $alpha2 = Timezones::getCountryCode($timezone);
        } catch (MissingResourceException) {
            // A zone without a country (UTC, Etc/GMT+1) places the member nowhere.
            return [];
        }

        $country = self::country($alpha2);

        return $country === null ? [] : [$country];
    }

    /**
     * The ranked hub list (see the class docblock), one indexed query.
     *
     * @param  list<string>  $countries  ISO alpha-3 codes
     * @return Collection<int, City>
     */
    private function rankedHubs(array $countries): Collection
    {
        return City::query()
            ->where('hidden', false)
            ->orderByDesc('featured')
            // DESC puts NULLs first in Postgres; a hub without a count ranks last.
            ->orderByRaw('members_count desc nulls last')
            ->when(
                $countries !== [],
                fn ($query) => $query->orderByRaw(
                    '(country in ('.implode(', ', array_fill(0, count($countries), '?')).')) desc',
                    $countries,
                ),
            )
            ->orderBy('city')
            ->limit(self::HUB_LIMIT)
            ->get();
    }
}
