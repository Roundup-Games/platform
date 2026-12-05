<?php

namespace Database\Factories;

use App\Models\City;
use App\Services\Geohash;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<City>
 */
class CityFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        // slug is unique. Str::random / Str::upper (backed by random_bytes),
        // not fake()->unique() — parallel test workers are separate processes
        // seeded identically and would collide on the shared DB (same
        // rationale as GameSystemFactory).
        $name = 'City '.Str::upper(Str::random(6));

        return [
            'slug' => Str::slug($name),
            'city' => $name,
            'country' => 'DEU',
            'region_prefix' => null,
            'intro' => null,
            'featured' => false,
            'hidden' => false,
            'upcoming_activity_count' => null,
            'verified_venues_count' => null,
            'members_count' => null,
            'recomputed_at' => null,
        ];
    }

    /**
     * A canonical city (D359): a row that carries an OSM identity and a
     * centroid — the state CityRegistryService leaves a resolved city in.
     * geohash_4 and region_prefix follow the centroid, as the registry
     * derives them, so pass a centroid here rather than to create().
     *
     * The OSM id is random with real entropy: the partial unique index on
     * the OSM triple must not turn two parallel workers into a race.
     *
     * @param  array<string, mixed>  $overrides
     */
    public function canonical(array $overrides = []): static
    {
        return $this->state(function () use ($overrides): array {
            $latitude = $overrides['latitude'] ?? fake()->latitude(47.0, 54.0);
            $longitude = $overrides['longitude'] ?? fake()->longitude(6.0, 14.0);
            $geohash = Geohash::tilePrefix((float) $latitude, (float) $longitude, 4);

            return array_merge([
                'osm_type' => 'R',
                'osm_id' => random_int(1, 2_000_000_000),
                'osm_class' => 'boundary',
                'wikidata_id' => null,
                'latitude' => $latitude,
                'longitude' => $longitude,
                'geohash_4' => $geohash,
                'region_prefix' => substr($geohash, 0, 3),
            ], $overrides);
        });
    }

    /**
     * Curated translatable hero intro in both supported locales.
     */
    public function withIntro(?string $en = null, ?string $de = null): static
    {
        return $this->state(fn (array $attributes): array => [
            'intro' => [
                'en' => $en ?? 'Discover tabletop sessions near '.($attributes['city'] ?? 'this city').'.',
                'de' => $de ?? 'Entdecke Tabletop-Runden in der Nähe von '.($attributes['city'] ?? 'dieser Stadt').'.',
            ],
        ]);
    }

    /**
     * What OpenStreetMap calls the city in each language (D390) — the
     * state CityRegistryService leaves an identified hub in.
     *
     * @param  array<string, string>  $names  locale => name
     */
    public function localized(array $names): static
    {
        return $this->state(fn (): array => [
            'display_name' => $names,
        ]);
    }

    /**
     * Featured — surfaces the city on the /discover featured-cities rail.
     */
    public function featured(): static
    {
        return $this->state(fn (): array => [
            'featured' => true,
        ]);
    }

    /**
     * Hidden — excluded from every public city-hub surface.
     */
    public function hidden(): static
    {
        return $this->state(fn (): array => [
            'hidden' => true,
        ]);
    }
}
