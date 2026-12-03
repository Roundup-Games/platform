<?php

namespace Database\Factories;

use App\Enums\HomeAreaPrecision;
use App\Models\City;
use App\Models\User;
use App\Services\Geohash;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->firstName().' '.fake()->lastName(),
            'email' => static function () {
                // Parallel-safe unique email. Faker's unique() pool is per-process,
                // so under `pest --parallel` each worker starts from the same
                // sequence and generates colliding emails → users_email_unique
                // violations. Combining the parallel worker token (TEST_TOKEN)
                // and a UUID-4 makes the email globally unique across workers
                // without relying on the per-process faker pool. The .test TLD
                // is reserved (RFC 6761) so these never route to real mailboxes.
                // Str::uuid() (UUID v4) is collision-resistant by construction —
                // uniqid('', true) is time-based and weaker under load.
                $token = getenv('TEST_TOKEN') ?: '0';

                return 'user-'.$token.'-'.Str::uuid()->toString().'@test.test';
            },
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),

            // Explicitly hydrate the remaining users columns application code
            // may read on a freshly created instance. These carry DB defaults
            // or are nullable, so a bare INSERT leaves them absent from the
            // in-memory model — which Model::shouldBeStrict() (enabled in all
            // non-production environments) correctly refuses to let code read
            // as silent nulls. Every value below mirrors the schema default
            // exactly (weekly_digest_enabled defaults TRUE; the consent/flag
            // booleans default FALSE), so behavior is unchanged — the
            // attributes are merely present instead of missing.
            // attributes are merely present instead of missing. preferred_language
            // stays null (the column is nullable): a fresh user has expressed no
            // preference yet — locale-sensitive code falls back to the app or
            // entity locale, which is exactly the pre-strict behavior.
            'preferred_language' => null,
            // Per-user IANA timezone (R089): null until captured at login.
            'timezone' => null,
            'profile_complete' => false,
            'weekly_digest_enabled' => true,
            'gender_consent' => false,
            'analytics_consent' => false,
            'privacy_policy_accepted_at' => null,
            'terms_accepted_at' => null,
            'is_disabled' => false,
            'disabled_at' => null,
            'can_create_public_entries' => false,
            'password_set_at' => null,
            'paddle_id' => null,
            'trial_ends_at' => null,
            'last_login_at' => null,
            'slug' => null,
            'location_id' => null,
            'bio' => null,
            'avatar_url' => null,
            'pronouns' => null,
            'phone' => null,
            'gender' => null,
            'privacy_settings' => null,
            'notification_settings' => null,
            'reliability_score' => null,
            'reliability_computed_at' => null,
            'profile_updated_at' => null,
            'max_links_per_entity' => 10,
            'anonymized_at' => null,
            'signup_oauth_provider' => null,
            'first_touch_referer_domain' => null,
            'first_touch_path' => null,
            'signup_content_type' => null,
            'signup_content_slug' => null,
            // A member's home area (D351): null until a test gives one through
            // withHomeArea() or HomeAreaService.
            'home_city_id' => null,
            'home_precision' => null,
            'home_latitude' => null,
            'home_longitude' => null,
            'home_geohash_4' => null,
            'home_geohash_5' => null,
            'home_district' => null,
            'home_source' => null,
            'home_set_at' => null,
        ];
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    /**
     * Indicate that the user was created via OAuth (no password set).
     */
    public function oauthUser(): static
    {
        return $this->state(fn (array $attributes) => [
            'password' => null,
            'password_set_at' => null,
        ]);
    }

    /**
     * A member with a home area (D351, D352), stored the way HomeAreaService
     * stores it: hub precision when only a hub is given, neighborhood
     * precision when a cell is given too.
     *
     * The columns are derived here from the hub's centroid and the cell's
     * centre, exactly as the service derives them, and no service is called:
     * a fixture never resolves a city or asks a geocoder (D366). So the
     * district stays null, and the source too — a fixture came from none of
     * the paths a source names. A hub that carries no centroid places its
     * members nowhere (coordinates and tiles null), as it does for the
     * service.
     *
     * @throws InvalidArgumentException when no hub is given, or the cell is not a 5-character geohash cell
     */
    public function withHomeArea(?City $city = null, ?string $cell = null): static
    {
        if ($city === null) {
            throw new InvalidArgumentException('A home area needs a hub: pass the city, and optionally the cell of a neighborhood.');
        }

        if ($cell !== null && strlen($cell) !== 5) {
            throw new InvalidArgumentException('A neighborhood is a 5-character geohash cell.');
        }

        return $this->state(function () use ($city, $cell): array {
            $latitude = $city->latitude;
            $longitude = $city->longitude;

            if ($cell !== null) {
                $centre = Geohash::cellCentre($cell);

                $latitude = sprintf('%.7F', $centre['lat']);
                $longitude = sprintf('%.7F', $centre['lng']);
            }

            $placement = $latitude === null || $longitude === null
                ? ['home_latitude' => null, 'home_longitude' => null, 'home_geohash_4' => null, 'home_geohash_5' => null]
                : [
                    'home_latitude' => $latitude,
                    'home_longitude' => $longitude,
                    'home_geohash_4' => Geohash::tilePrefix((float) $latitude, (float) $longitude, 4),
                    'home_geohash_5' => Geohash::tilePrefix((float) $latitude, (float) $longitude, 5),
                ];

            return [
                ...$placement,
                'home_city_id' => $city->getKey(),
                'home_precision' => ($cell === null ? HomeAreaPrecision::Hub : HomeAreaPrecision::Neighborhood)->value,
                'home_district' => null,
                'home_source' => null,
                'home_set_at' => now(),
            ];
        });
    }
}
