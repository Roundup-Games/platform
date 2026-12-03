<?php

namespace App\Filament\Components;

use App\Models\City;
use Closure;
use Filament\Forms\Components\Placeholder;
use Illuminate\Database\Eloquent\Model;

/**
 * A city hub's canonical identity (D359) as read-only form entries: the
 * OpenStreetMap object (type, id, class), the Wikidata id and the centroid.
 *
 * Entries never reach the form data, so a form that shows the identity can
 * never write it — only CityRegistryService does. The city form shows the
 * identity of its own row; the location form that of the linked hub.
 */
final class CanonicalIdentityPlaceholders
{
    /** A row that predates D359 and has not been resolved to an OSM city yet. */
    public const UNRESOLVED = 'Not resolved to an OpenStreetMap city yet';

    /** A value the registry does not hold for a resolved city (the Wikidata id is optional). */
    public const ABSENT = '—';

    /**
     * @param  Closure(Model|null): ?City  $cityOf  the city whose identity is shown, for the form's record
     * @param  string|null  $labelPrefix  tells the hub's identity apart from the record's own fields
     * @return array<int, Placeholder>
     */
    public static function make(Closure $cityOf, ?string $labelPrefix = null): array
    {
        $label = static fn (string $suffix): string => $labelPrefix === null ? $suffix : "{$labelPrefix} {$suffix}";

        $content = static function (Closure $format) use ($cityOf): Closure {
            return static function (?Model $record) use ($cityOf, $format): string {
                $city = $cityOf($record);

                return $city !== null && $city->hasCanonicalIdentity() ? $format($city) : self::UNRESOLVED;
            };
        };

        return [
            Placeholder::make('osm_type')
                ->label($label('OSM type'))
                ->content($content(fn (City $city): string => self::osmType($city->osm_type))),
            Placeholder::make('osm_id')
                ->label($label('OSM id'))
                ->content($content(fn (City $city): string => self::present($city->osm_id))),
            Placeholder::make('osm_class')
                ->label($label('OSM class'))
                ->content($content(fn (City $city): string => self::present($city->osm_class))),
            Placeholder::make('wikidata_id')
                ->label($label('Wikidata id'))
                ->content($content(fn (City $city): string => self::present($city->wikidata_id))),
            Placeholder::make('centroid')
                ->label($label('Centroid'))
                ->content($content(fn (City $city): string => self::present($city->latitude).', '.self::present($city->longitude))),
        ];
    }

    /**
     * The stored one-letter OSM type (N, W or R) as the word for it.
     */
    public static function osmType(?string $osmType): string
    {
        return match ($osmType) {
            'N' => 'node',
            'W' => 'way',
            'R' => 'relation',
            default => self::present($osmType),
        };
    }

    /**
     * A stored value as shown in a form; blank values read as absent.
     */
    public static function present(string|int|null $value): string
    {
        return $value === null || $value === '' ? self::ABSENT : (string) $value;
    }
}
