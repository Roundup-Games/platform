<?php

namespace App\Support;

/**
 * The name a reader should see for a place that carries one name per
 * language (D390).
 *
 * City hubs store what OpenStreetMap calls them in each supported locale
 * (cities.display_name). Readers get their own language's name and the
 * registry name when that language has none — never an empty string.
 */
final class LocalizedName
{
    /**
     * @param  array<string, mixed>  $names  locale => name, as stored on the hub; values that are not non-empty strings count as absent
     * @param  string  $fallback  the name for a reader whose locale has no entry
     * @param  string|null  $locale  the reader's locale; the application's when null
     */
    public static function for(array $names, string $fallback, ?string $locale = null): string
    {
        $name = $names[$locale ?? app()->getLocale()] ?? null;

        if (! is_string($name)) {
            return $fallback;
        }

        $trimmed = trim($name);

        return $trimmed === '' ? $fallback : $trimmed;
    }

    /**
     * Keep only the entries a reader can be shown: a string locale and a
     * non-empty string name, trimmed.
     *
     * @param  array<string, mixed>  $names
     * @return array<string, string>
     */
    public static function clean(array $names): array
    {
        $clean = [];

        foreach ($names as $locale => $name) {
            if (is_string($name) && trim($name) !== '') {
                $clean[$locale] = trim($name);
            }
        }

        return $clean;
    }
}
