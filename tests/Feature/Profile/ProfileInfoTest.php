<?php

use App\Enums\ContentLanguage;
use App\Livewire\Profile\Show;
use App\Models\GameSystem;
use App\Models\Location;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;

// ── Profile Information Save ──────────────────────────

it('can save profile information', function () {
    $user = User::factory()->create([
        'profile_complete' => true,
        'email_verified_at' => now(),
    ]);

    Livewire::actingAs($user)
        ->test(Show::class)
        ->set('name', 'Updated Name')
        ->set('email', 'updated@example.com')
        ->set('gender', 'non-binary')
        ->set('gender_consent', true)
        ->set('pronouns', 'they/them')
        ->call('saveProfile')
        ->assertSet('saved', true);

    $fresh = $user->fresh();
    expect($fresh)
        ->name->toBe('Updated Name')
        ->email->toBe('updated@example.com')
        ->gender->toBe('non-binary')
        ->gender_consent->toBeTrue()
        ->pronouns->toBe('they/them');
});

// ── Retired columns (M086/S04-T03) ────────────────────
// users.phone and users.location_id exist until S07 drops them (the slice's
// integration closure). The profile owns neither any more: a save must leave
// whatever a member carried from before exactly as it is — never cleared,
// never written.

it('leaves the retired phone and location columns untouched on save', function () {
    $legacyLocation = Location::factory()->create([
        'city' => 'Tokyo',
        'country' => 'JP',
    ]);
    $user = User::factory()->create([
        'profile_complete' => true,
        'phone' => '+49 151 1234567',
        'location_id' => $legacyLocation->id,
    ]);

    Livewire::actingAs($user)
        ->test(Show::class)
        ->set('name', 'Updated Name')
        ->call('saveProfile')
        ->assertHasNoErrors()
        ->assertSet('saved', true);

    expect($user->fresh())
        ->name->toBe('Updated Name')
        ->phone->toBe('+49 151 1234567')
        ->location_id->toBe($legacyLocation->id);
});

it('can save game preferences independently', function () {
    $user = User::factory()->create([
        'profile_complete' => true,
    ]);
    $gs = GameSystem::factory()->create();

    Livewire::actingAs($user)
        ->test(Show::class)
        ->set('favoriteGameSystemIds', [$gs->id])
        ->call('savePreferences')
        ->assertSet('preferencesSaved', true);

    expect($user->fresh()->gameSystemPreferences()->pluck('game_systems.id')->toArray())->toContain($gs->id);
});

it('resets email verification when email changes', function () {
    $user = User::factory()->create([
        'profile_complete' => true,
        'email_verified_at' => now(),
    ]);

    Livewire::actingAs($user)
        ->test(Show::class)
        ->set('email', 'newemail@example.com')
        ->call('saveProfile')
        ->assertHasNoErrors();

    expect($user->fresh()->email_verified_at)->toBeNull();
});

it('does not reset email verification when email unchanged', function () {
    $user = User::factory()->create([
        'profile_complete' => true,
        'email_verified_at' => now(),
    ]);

    Livewire::actingAs($user)
        ->test(Show::class)
        ->set('name', 'New Name')
        ->call('saveProfile');

    expect($user->fresh()->email_verified_at)->not->toBeNull();
});

// ── Observability ─────────────────────────────────────

it('logs profile update event', function () {
    $user = User::factory()->create(['profile_complete' => true]);

    Log::shouldReceive('info')
        ->with('Profile updated', Mockery::type('array'))
        ->once();

    Livewire::actingAs($user)
        ->test(Show::class)
        ->set('name', 'New Name')
        ->call('saveProfile');

    // Behavioral backstop: the profile was actually updated.
    expect($user->fresh()->name)->toBe('New Name');
});

// ── Language Display ──────────────────────────────────

it('loads preferred_language on mount and shows the home area from the row', function () {
    $berlin = createHubCity('Berlin', 52.5173885, 13.3951309);
    $user = User::factory()->withHomeArea($berlin)->create([
        'profile_complete' => true,
        'preferred_language' => ContentLanguage::De,
    ]);

    Livewire::actingAs($user)
        ->test(Show::class)
        ->assertSet('preferredLanguage', 'de')
        ->assertSeeHtml('id="profile-area"')
        ->assertSeeHtml(__('location.content_area_hub', ['city' => 'Berlin']))
        ->assertDontSeeHtml('id="profile-phone"');
});

it('persists preferred_language on save', function () {
    $user = User::factory()->create([
        'profile_complete' => true,
        'preferred_language' => null,
    ]);

    Livewire::actingAs($user)
        ->test(Show::class)
        ->set('preferredLanguage', 'de')
        ->call('saveProfile')
        ->assertHasNoErrors()
        ->assertSet('saved', true);

    expect($user->fresh()->preferred_language)->toBe(ContentLanguage::De);
});

it('validates preferred_language must be a valid ContentLanguage value', function () {
    $user = User::factory()->create(['profile_complete' => true]);

    Livewire::actingAs($user)
        ->test(Show::class)
        ->set('preferredLanguage', 'invalid-lang')
        ->call('saveProfile')
        ->assertHasErrors(['preferredLanguage']);
});

// ── Bio Field ─────────────────────────────────────────

it('can save bio field', function () {
    $user = User::factory()->create([
        'profile_complete' => true,
        'email_verified_at' => now(),
    ]);

    Livewire::actingAs($user)
        ->test(Show::class)
        ->set('name', 'Valid Test Name')
        ->set('email', $user->email)
        ->set('bio', 'Hello, I am a tabletop gaming enthusiast!')
        ->call('saveProfile')
        ->assertSet('saved', true);

    expect($user->fresh()->bio)->toBe('Hello, I am a tabletop gaming enthusiast!');
});

it('strips HTML tags from bio on save', function () {
    $user = User::factory()->create([
        'profile_complete' => true,
        'email_verified_at' => now(),
    ]);

    Livewire::actingAs($user)
        ->test(Show::class)
        ->set('name', 'Valid Test Name')
        ->set('email', $user->email)
        ->set('bio', 'Hello <b>world</b> <i>italic</i>')
        ->call('saveProfile')
        ->assertSet('saved', true);

    expect($user->fresh()->bio)->toBe('Hello world italic');
});

it('rejects bio exceeding 500 characters', function () {
    $user = User::factory()->create([
        'profile_complete' => true,
        'email_verified_at' => now(),
    ]);

    Livewire::actingAs($user)
        ->test(Show::class)
        ->set('name', 'Valid Test Name')
        ->set('email', $user->email)
        ->set('bio', str_repeat('a', 501))
        ->call('saveProfile')
        ->assertHasErrors(['bio' => 'max']);
});

it('allows null bio to clear the field', function () {
    $user = User::factory()->create([
        'profile_complete' => true,
        'email_verified_at' => now(),
        'bio' => 'Old bio text',
    ]);

    Livewire::actingAs($user)
        ->test(Show::class)
        ->set('name', 'Valid Test Name')
        ->set('email', $user->email)
        ->set('bio', '')
        ->call('saveProfile')
        ->assertSet('saved', true);

    expect($user->fresh()->bio)->toBeNull();
});

// ── Gender consent management (GDPR Art. 9) ──────────

it('stores gender as null when consent is not given on profile save', function () {
    $user = User::factory()->create([
        'profile_complete' => true,
        'email_verified_at' => now(),
        'gender_consent' => false,
    ]);

    Livewire::actingAs($user)
        ->test(Show::class)
        ->set('gender', 'female')
        ->set('gender_consent', false)
        ->call('saveProfile');

    expect($user->fresh()->gender)->toBeNull()
        ->and($user->fresh()->gender_consent)->toBeFalse();
});

it('stores gender when consent is given on profile save', function () {
    $user = User::factory()->create([
        'profile_complete' => true,
        'email_verified_at' => now(),
        'gender_consent' => false,
    ]);

    Livewire::actingAs($user)
        ->test(Show::class)
        ->set('gender', 'female')
        ->set('gender_consent', true)
        ->call('saveProfile');

    expect($user->fresh()->gender)->toBe('female')
        ->and($user->fresh()->gender_consent)->toBeTrue();
});

it('clears gender when consent is revoked on profile save', function () {
    $user = User::factory()->create([
        'profile_complete' => true,
        'email_verified_at' => now(),
        'gender' => 'female',
        'gender_consent' => true,
    ]);

    Livewire::actingAs($user)
        ->test(Show::class)
        ->set('gender_consent', false)
        ->call('saveProfile');

    expect($user->fresh()->gender)->toBeNull()
        ->and($user->fresh()->gender_consent)->toBeFalse();
});
