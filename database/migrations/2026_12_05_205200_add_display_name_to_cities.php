<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * A city hub's name in each language (D390).
 *
 * `cities.city` is the registry name: the text a hub was keyed on, and what
 * every search tier and the rebuild group by. It is one string, so a hub
 * typed as "Munich" stayed "Munich" for a German reader. This column holds
 * what OpenStreetMap knows as `name:<locale>` ({"en": "Munich", "de":
 * "München"}): CityRegistryService writes it when a hub takes its identity,
 * the back office edits it per locale (spatie/translatable, like `intro` and
 * the SEO fields), and a missing locale falls back to `city`.
 *
 * The name search's similarity tier reads these translations next to `city`
 * (CityRegistryService::searchByName), so each supported locale gets the
 * trigram index `city` already has.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cities', function (Blueprint $table): void {
            $table->jsonb('display_name')->nullable();
        });

        // pg_trgm is marked trusted, and every environment already carries it
        // (the base schema installs it); the guard keeps a fresh database
        // from failing on the indexes below.
        DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');

        foreach (self::indexLocales() as $locale) {
            DB::statement(sprintf(
                "CREATE INDEX cities_display_name_%s_trgm_idx ON cities USING gin (((display_name)->>'%s') gin_trgm_ops)",
                $locale,
                $locale,
            ));
        }
    }

    public function down(): void
    {
        foreach (self::indexLocales() as $locale) {
            DB::statement(sprintf('DROP INDEX IF EXISTS cities_display_name_%s_trgm_idx', $locale));
        }

        Schema::table('cities', function (Blueprint $table): void {
            $table->dropColumn('display_name');
        });
    }

    /**
     * The locales that get a trigram index: the application's supported
     * locales. Only a bare language code reaches an identifier — anything
     * else in the config is skipped, and a config without one gets "en".
     *
     * @return list<string>
     */
    private static function indexLocales(): array
    {
        $configured = config('app.available_locales', ['en']);
        $indexLocales = [];

        foreach (is_array($configured) ? $configured : ['en'] as $locale) {
            if (is_string($locale) && preg_match('/^[a-z]{2}(_[A-Za-z]{2})?$/', $locale) === 1) {
                $indexLocales[] = $locale;
            }
        }

        return $indexLocales === [] ? ['en'] : $indexLocales;
    }
};
