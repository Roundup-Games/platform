<?php

namespace Database\Factories;

use App\Enums\VenueType;
use App\Models\City;
use App\Models\Location;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Location>
 */
class LocationFactory extends Factory
{
    protected $model = Location::class;

    public function definition(): array
    {
        // City is a plain label here: saving a location never writes the
        // city registry (D366), so the default needs no unique name. Tests
        // that mean a specific hub create the City and attach the location
        // with inCity().
        return [
            'name' => fake()->company().' '.fake()->randomElement(['Spielhalle', 'Café', 'Community Center', 'Games Store']),
            'description' => fake()->optional()->sentence(),
            'address' => fake()->streetAddress(),
            'city' => fake()->city(),
            'postal_code' => fake()->postcode(),
            'country' => fake()->randomElement(['DEU', 'AUT', 'CHE']),
            'latitude' => fake()->latitude(47.0, 54.0),
            'longitude' => fake()->longitude(6.0, 14.0),
            'place_id' => 'ChIJ'.fake()->regexify('[A-Za-z0-9_-]{25}'),
            'source' => fake()->randomElement(['google', 'manual', 'geocode']),
            'metadata' => null,
        ];
    }

    /**
     * A location that belongs to one hub (D359): linked to the city, and
     * carrying its name and country as labels. Saving links nothing by
     * itself — this state is how a fixture joins a hub.
     */
    public function inCity(City $city): static
    {
        return $this->state(fn (): array => [
            'city_id' => $city->getKey(),
            'city' => $city->city,
            'country' => $city->country,
        ]);
    }

    /**
     * Indicate that the location is a verified venue.
     */
    public function verifiedVenue(): static
    {
        return $this->state(fn () => [
            'is_verified' => true,
            'venue_type' => fake()->randomElement(VenueType::cases())->value,
            'venue_notes' => fake()->optional()->sentence(),
            'website_url' => fake()->optional()->url(),
        ]);
    }

    /**
     * A venue an admin handed to a manager without verifying it
     * (VenueClaimService::approveClaim): managed, so it has a public page
     * (Location::scopePublicVenuePage reads is_verified or managed_by),
     * although is_verified stays false — the managed-but-unverified edge.
     * A café on purpose: only a commercial type has a public page.
     */
    public function managedBy(User $manager): static
    {
        return $this->state(fn (): array => [
            'managed_by' => $manager->getKey(),
            'is_verified' => false,
            'venue_type' => VenueType::Cafe->value,
        ]);
    }

    /**
     * A merged tombstone (D358): a duplicate that was merged into $survivor.
     * Invisible to every Location query by default (the `unmerged` global
     * scope) — read one with Location::withoutGlobalScope('unmerged').
     *
     * No slug is generated for a tombstone, whatever its verification state:
     * pass one to model a venue whose old public URL must keep resolving.
     */
    public function mergedInto(Location $survivor): static
    {
        return $this->state(fn (): array => [
            'merged_into_id' => $survivor->getKey(),
        ]);
    }
}
