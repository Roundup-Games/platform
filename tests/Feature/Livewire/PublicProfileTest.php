<?php

use App\Enums\ParticipantRole;
use App\Enums\RelationshipType;
use App\Livewire\Profile\PublicProfile;
use App\Models\BadgeDefinition;
use App\Models\BadgeUser;
use App\Models\Game;
use App\Models\GameParticipant;
use App\Models\User;
use App\Models\UserRelationship;
use Livewire\Livewire;

// ═══════════════════════════════════════════════════════════
// HELPERS
// ═══════════════════════════════════════════════════════════

// Badge-fixture serialization: see serializeBadgeDefinitionWrites() in tests/Pest.php.
beforeEach(fn () => serializeBadgeDefinitionWrites());

function createProfileUser(array $overrides = []): User
{
    return User::factory()->create(array_merge([
        'profile_complete' => true,
        'pronouns' => 'they/them',
    ], $overrides));
}

// ═══════════════════════════════════════════════════════════
// PAGE LOADS
// ═══════════════════════════════════════════════════════════

describe('Public Profile page loads', function () {
    it('renders via Livewire for an unauthenticated visitor', function () {
        $user = createProfileUser();

        Livewire::test(PublicProfile::class, ['user' => $user])
            ->assertOk()
            ->assertSee($user->name);
    });

    it('renders for an authenticated user viewing another profile', function () {
        $viewer = createProfileUser();
        $profileUser = createProfileUser(['name' => 'Profile Target']);

        Livewire::actingAs($viewer)
            ->test(PublicProfile::class, ['user' => $profileUser])
            ->assertOk()
            ->assertSee('Profile Target');
    });

    it('shows own profile name without action buttons', function () {
        $user = createProfileUser();

        $html = Livewire::actingAs($user)
            ->test(PublicProfile::class, ['user' => $user])
            ->assertSet('isOwnProfile', true)
            ->html();

        // Assert against the wire:click directive, not the bare label string:
        // 'Block' / 'Follow' also appear inside the Livewire snapshot JSON
        // (hasBlocked / isBlockedBy / isFollowing) and would false-positive.
        expect($html)
            ->not->toContain('wire:click="block"')
            ->not->toContain('wire:click="follow"');
    });

});

// ═══════════════════════════════════════════════════════════
// PROFILE CONTENT
// ═══════════════════════════════════════════════════════════

describe('Public Profile displays user data', function () {
    it('shows Friends badge for mutual follows', function () {
        $viewer = createProfileUser();
        $profileUser = createProfileUser(['name' => 'Friend User']);
        UserRelationship::follow($viewer, $profileUser);
        UserRelationship::follow($profileUser, $viewer);

        Livewire::actingAs($viewer)
            ->test(PublicProfile::class, ['user' => $profileUser])
            ->assertSet('isFriend', true)
            ->assertSee('Friends');
    });
});

// ═══════════════════════════════════════════════════════════
// FOLLOW / UNFOLLOW ACTIONS
// ═══════════════════════════════════════════════════════════

describe('Follow / Unfollow actions', function () {
    it('follows a user', function () {
        $viewer = createProfileUser();
        $profileUser = createProfileUser();

        Livewire::actingAs($viewer)
            ->test(PublicProfile::class, ['user' => $profileUser])
            ->assertSet('isFollowing', false)
            ->call('follow')
            ->assertSet('isFollowing', true);

        expect($viewer->isFollowing($profileUser))->toBeTrue();
    });

    it('unfollows a user', function () {
        $viewer = createProfileUser();
        $profileUser = createProfileUser();
        UserRelationship::follow($viewer, $profileUser);

        Livewire::actingAs($viewer)
            ->test(PublicProfile::class, ['user' => $profileUser])
            ->assertSet('isFollowing', true)
            ->call('unfollow')
            ->assertSet('isFollowing', false);

        expect($viewer->isFollowing($profileUser))->toBeFalse();
    });

    it('detects friend status after mutual follow', function () {
        $viewer = createProfileUser();
        $profileUser = createProfileUser();
        // profileUser already follows viewer
        UserRelationship::follow($profileUser, $viewer);

        Livewire::actingAs($viewer)
            ->test(PublicProfile::class, ['user' => $profileUser])
            ->assertSet('isFollowedBy', true)
            ->assertSet('isFriend', false)
            ->call('follow')
            ->assertSet('isFriend', true);
    });

    it('cannot follow self', function () {
        $user = createProfileUser();

        Livewire::actingAs($user)
            ->test(PublicProfile::class, ['user' => $user])
            ->call('follow');

        expect(UserRelationship::where('user_id', $user->id)
            ->where('related_user_id', $user->id)
            ->exists())->toBeFalse();
    });

    it('cannot follow when blocked by target', function () {
        $viewer = createProfileUser();
        $profileUser = createProfileUser();
        UserRelationship::block($profileUser, $viewer);

        Livewire::actingAs($viewer)
            ->test(PublicProfile::class, ['user' => $profileUser])
            ->assertSet('isBlockedBy', true)
            ->call('follow');

        expect($viewer->isFollowing($profileUser))->toBeFalse();
    });
});

// ═══════════════════════════════════════════════════════════
// BLOCK / UNBLOCK ACTIONS
// ═══════════════════════════════════════════════════════════

describe('Block / Unblock actions', function () {
    it('blocks a user', function () {
        $viewer = createProfileUser();
        $profileUser = createProfileUser();

        Livewire::actingAs($viewer)
            ->test(PublicProfile::class, ['user' => $profileUser])
            ->assertSet('hasBlocked', false)
            ->call('block')
            ->assertSet('hasBlocked', true);

        expect($viewer->hasBlocked($profileUser))->toBeTrue();
    });

    it('removes follow on block', function () {
        $viewer = createProfileUser();
        $profileUser = createProfileUser();
        UserRelationship::follow($viewer, $profileUser);
        UserRelationship::follow($profileUser, $viewer);

        Livewire::actingAs($viewer)
            ->test(PublicProfile::class, ['user' => $profileUser])
            ->assertSet('isFollowing', true)
            ->assertSet('isFollowedBy', true)
            ->call('block')
            ->assertSet('isFollowing', false)
            ->assertSet('isFollowedBy', false)
            ->assertSet('isFriend', false);
    });

    it('unblocks a user', function () {
        $viewer = createProfileUser();
        $profileUser = createProfileUser();
        UserRelationship::block($viewer, $profileUser);

        Livewire::actingAs($viewer)
            ->test(PublicProfile::class, ['user' => $profileUser])
            ->assertSet('hasBlocked', true)
            ->call('unblock')
            ->assertSet('hasBlocked', false);

        expect($viewer->hasBlocked($profileUser))->toBeFalse();
    });

    it('cannot block self', function () {
        $user = createProfileUser();

        Livewire::actingAs($user)
            ->test(PublicProfile::class, ['user' => $user])
            ->call('block');

        expect(UserRelationship::where('user_id', $user->id)
            ->where('related_user_id', $user->id)
            ->where('type', RelationshipType::Block)
            ->exists())->toBeFalse();
    });

    it('blocked profile shows limited info when viewer is blocked', function () {
        $viewer = createProfileUser();
        $profileUser = createProfileUser(['pronouns' => 'she/her']);
        UserRelationship::block($profileUser, $viewer);

        Livewire::actingAs($viewer)
            ->test(PublicProfile::class, ['user' => $profileUser])
            ->assertSet('isBlockedBy', true)
            ->assertDontSee('she/her')
            ->assertSee('not available');
    });
});

// ═══════════════════════════════════════════════════════════
// UNAUTHENTICATED VIEWER
// ═══════════════════════════════════════════════════════════

describe('Unauthenticated viewer', function () {
    it('sees login prompt instead of action buttons', function () {
        $profileUser = createProfileUser();

        Livewire::test(PublicProfile::class, ['user' => $profileUser])
            ->assertSee('Log in to follow')
            ->assertDontSee('wire:click="follow"');
    });

});

// ═══════════════════════════════════════════════════════════
// GAME & CAMPAIGN VISIBILITY ON PROFILE
// ═══════════════════════════════════════════════════════════

describe('Game session visibility on profile', function () {
    it('shows public owned games to a stranger', function () {
        $profileUser = createProfileUser();
        $game = Game::factory()->create([
            'owner_id' => $profileUser->id,
            'visibility' => 'public',
            'status' => 'scheduled',
            'date_time' => now()->addDays(5),
        ]);

        $viewer = createProfileUser();

        Livewire::actingAs($viewer)
            ->test(PublicProfile::class, ['user' => $profileUser])
            ->assertViewHas('games', fn ($games) => $games->contains('id', $game->id));
    });

    it('hides protected games from a stranger', function () {
        $profileUser = createProfileUser();
        Game::factory()->create([
            'owner_id' => $profileUser->id,
            'visibility' => 'protected',
            'status' => 'scheduled',
            'date_time' => now()->addDays(5),
        ]);

        $viewer = createProfileUser();

        Livewire::actingAs($viewer)
            ->test(PublicProfile::class, ['user' => $profileUser])
            ->assertViewHas('games', fn ($games) => $games->isEmpty());
    });

    it('shows protected games to a friend', function () {
        $profileUser = createProfileUser();
        $viewer = createProfileUser();

        // Mutual follow = friends
        UserRelationship::follow($viewer, $profileUser);
        UserRelationship::follow($profileUser, $viewer);

        $game = Game::factory()->create([
            'owner_id' => $profileUser->id,
            'visibility' => 'protected',
            'status' => 'scheduled',
            'date_time' => now()->addDays(5),
        ]);

        Livewire::actingAs($viewer)
            ->test(PublicProfile::class, ['user' => $profileUser])
            ->assertViewHas('games', fn ($games) => $games->contains('id', $game->id));
    });

    it('never shows private games even to friends', function () {
        $profileUser = createProfileUser();
        $viewer = createProfileUser();

        UserRelationship::follow($viewer, $profileUser);
        UserRelationship::follow($profileUser, $viewer);

        Game::factory()->create([
            'owner_id' => $profileUser->id,
            'visibility' => 'private',
            'status' => 'scheduled',
            'date_time' => now()->addDays(5),
        ]);

        Livewire::actingAs($viewer)
            ->test(PublicProfile::class, ['user' => $profileUser])
            ->assertViewHas('games', fn ($games) => $games->isEmpty());
    });

    it('shows games the profile user participates in (not just owns)', function () {
        $profileUser = createProfileUser();
        $otherOwner = createProfileUser();

        $game = Game::factory()->create([
            'owner_id' => $otherOwner->id,
            'visibility' => 'public',
            'status' => 'scheduled',
            'date_time' => now()->addDays(5),
        ]);

        GameParticipant::factory()->create([
            'game_id' => $game->id,
            'user_id' => $profileUser->id,
        ]);

        $viewer = createProfileUser();

        Livewire::actingAs($viewer)
            ->test(PublicProfile::class, ['user' => $profileUser])
            ->assertViewHas('games', fn ($games) => $games->contains('id', $game->id));
    });

    it('does not show past games', function () {
        $profileUser = createProfileUser();
        Game::factory()->create([
            'owner_id' => $profileUser->id,
            'visibility' => 'public',
            'status' => 'scheduled',
            'date_time' => now()->subDays(5),
        ]);

        $viewer = createProfileUser();

        Livewire::actingAs($viewer)
            ->test(PublicProfile::class, ['user' => $profileUser])
            ->assertViewHas('games', fn ($games) => $games->isEmpty());
    });

    it('deduplicates when user owns and participates in same game', function () {
        $profileUser = createProfileUser();
        $game = Game::factory()->create([
            'owner_id' => $profileUser->id,
            'visibility' => 'public',
            'status' => 'scheduled',
            'date_time' => now()->addDays(5),
        ]);

        GameParticipant::factory()->create([
            'game_id' => $game->id,
            'user_id' => $profileUser->id,
            'role' => ParticipantRole::Owner->value,
        ]);

        $viewer = createProfileUser();

        Livewire::actingAs($viewer)
            ->test(PublicProfile::class, ['user' => $profileUser])
            ->assertViewHas('games', fn ($games) => $games->count() === 1);
    });

    it('shows no games for blocked viewer', function () {
        $profileUser = createProfileUser();
        $viewer = createProfileUser();

        UserRelationship::block($profileUser, $viewer);

        Game::factory()->create([
            'owner_id' => $profileUser->id,
            'visibility' => 'public',
            'status' => 'scheduled',
            'date_time' => now()->addDays(5),
        ]);

        Livewire::actingAs($viewer)
            ->test(PublicProfile::class, ['user' => $profileUser])
            ->assertViewHas('games', fn ($games) => $games->isEmpty());
    });

    it('own profile sees all games including private', function () {
        $profileUser = createProfileUser();
        Game::factory()->create([
            'owner_id' => $profileUser->id,
            'visibility' => 'private',
            'status' => 'scheduled',
            'date_time' => now()->addDays(5),
        ]);

        Livewire::actingAs($profileUser)
            ->test(PublicProfile::class, ['user' => $profileUser])
            ->assertViewHas('games', fn ($games) => $games->count() === 1);
    });

    it('shows public games to guest (unauthenticated)', function () {
        $profileUser = createProfileUser();
        Game::factory()->create([
            'owner_id' => $profileUser->id,
            'visibility' => 'public',
            'status' => 'scheduled',
            'date_time' => now()->addDays(5),
        ]);

        Livewire::test(PublicProfile::class, ['user' => $profileUser])
            ->assertViewHas('games', fn ($games) => $games->count() === 1);
    });
});

// ═══════════════════════════════════════════════════════════
// BIO DISPLAY
// ═══════════════════════════════════════════════════════════

describe('Bio display on public profile', function () {
    it('shows bio when set', function () {
        $user = createProfileUser(['bio' => 'I love tabletop RPGs!']);

        Livewire::test(PublicProfile::class, ['user' => $user])
            ->assertSee('I love tabletop RPGs!');
    });

    it('does not show bio section when bio is empty', function () {
        $user = createProfileUser(['bio' => null]);

        Livewire::test(PublicProfile::class, ['user' => $user])
            ->assertDontSee('I love');
    });

    it('preserves line breaks in bio', function () {
        $user = createProfileUser(['bio' => "Line one\nLine two"]);

        $html = Livewire::test(PublicProfile::class, ['user' => $user])
            ->html();

        expect($html)->toContain('Line one');
        expect($html)->toContain('Line two');
    });
});

// ═══════════════════════════════════════════════════════════
// BADGE SHELF
// ═══════════════════════════════════════════════════════════

describe('Badge shelf on public profile', function () {
    it('renders held badges for a guest viewer', function () {
        $profileUser = createProfileUser();

        BadgeUser::factory()
            ->for($profileUser)
            ->for(BadgeDefinition::factory()->create([
                'key' => 'debut',
                'name_key' => 'badges.content_badge_debut_name',
            ]))
            ->create();

        Livewire::test(PublicProfile::class, ['user' => $profileUser])
            ->assertSee(__('badges.content_badge_shelf_title'))
            ->assertSee(__('badges.content_badge_debut_name'));
    });

    it('hides revoked holds from the public shelf', function () {
        $profileUser = createProfileUser();

        BadgeUser::factory()
            ->for($profileUser)
            ->for(BadgeDefinition::factory()->create([
                'key' => 'debut',
                'name_key' => 'badges.content_badge_debut_name',
            ]))
            ->create();
        BadgeUser::factory()
            ->for($profileUser)
            ->for(BadgeDefinition::factory()->create([
                'key' => 'chartered',
                'name_key' => 'badges.content_badge_chartered_name',
            ]))
            ->revoked()
            ->create();

        Livewire::test(PublicProfile::class, ['user' => $profileUser])
            ->assertSee(__('badges.content_badge_debut_name'))
            ->assertDontSee(__('badges.content_badge_chartered_name'));
    });

    it('greys lapsed holds with the re-earn caption', function () {
        $profileUser = createProfileUser();

        BadgeUser::factory()
            ->for($profileUser)
            ->for(BadgeDefinition::factory()->create([
                'key' => 'first_seat',
                'name_key' => 'badges.content_badge_first_seat_name',
            ]))
            ->lapsed()
            ->create();

        Livewire::test(PublicProfile::class, ['user' => $profileUser])
            ->assertSee(__('badges.content_badge_first_seat_name'))
            ->assertSee(__('badges.content_badge_state_re_earn'));
    });

    it('keeps the shelf unreachable for anonymized profiles (mount 404)', function () {
        $anonymized = createProfileUser();
        $anonymized->forceFill(['anonymized_at' => now()])->saveQuietly();

        // Livewire::test swallows mount aborts, so the 404 contract is
        // pinned at HTTP level (SlugRoutingTest / ViewSessionZeroTest
        // precedent): the whole page — shelf included — is unreachable.
        $this->get('/'.app()->getLocale().'/u/'.$anonymized->slug)->assertNotFound();
    });
});

// ═══════════════════════════════════════════════════════════
// HOME AREA (M086/S04-T03)
// ═══════════════════════════════════════════════════════════
// The page shows the member's home area (User::homeArea(), D351) — the hub,
// and the district at neighborhood precision — under the owner's 'location'
// privacy field and nothing else. Asserted on the rendered HTML (KNOWLEDGE
// L417), the wording through __() (K004).

describe('Home area on the public profile', function () {
    it('shows the home city to a guest under a public location setting', function () {
        $berlin = createHubCity('Berlin', 52.5173885, 13.3951309);
        $profileUser = User::factory()->withHomeArea($berlin)->create(['profile_complete' => true]);

        Livewire::test(PublicProfile::class, ['user' => $profileUser])
            ->assertSeeHtml('data-profile-area')
            ->assertSeeHtml(__('location.content_area_hub', ['city' => 'Berlin']));
    });

    it('shows the city only at neighborhood precision: the neighborhood is the member\'s own to see', function () {
        // The brief: "Berlin · Mitte" on their own profile, "the city on their public
        // profile". The profile editor shows the refinement; a visitor gets the hub.
        $berlin = createHubCity('Berlin', 52.5173885, 13.3951309);
        $profileUser = User::factory()->withHomeArea($berlin, 'u33db')->create(['profile_complete' => true]);
        $profileUser->forceFill(['home_district' => 'Kreuzberg'])->save();

        Livewire::test(PublicProfile::class, ['user' => $profileUser->fresh()])
            ->assertSeeHtml(__('location.content_area_hub', ['city' => 'Berlin']))
            ->assertDontSee(__('location.content_area_neighborhood', ['city' => 'Berlin', 'district' => 'Kreuzberg'], 'en'))
            ->assertDontSee('Kreuzberg');
    });

    it('hides the area from a stranger under a friends-only location setting', function () {
        $berlin = createHubCity('Berlin', 52.5173885, 13.3951309);
        $profileUser = User::factory()->withHomeArea($berlin)->create([
            'profile_complete' => true,
            'privacy_settings' => ['location' => 'friends'],
        ]);
        $viewer = createProfileUser();

        Livewire::actingAs($viewer)
            ->test(PublicProfile::class, ['user' => $profileUser])
            ->assertDontSeeHtml('data-profile-area')
            ->assertDontSeeHtml(__('location.content_area_hub', ['city' => 'Berlin']));
    });

    it('shows the area to a friend under a friends-only location setting', function () {
        $berlin = createHubCity('Berlin', 52.5173885, 13.3951309);
        $profileUser = User::factory()->withHomeArea($berlin)->create([
            'profile_complete' => true,
            'privacy_settings' => ['location' => 'friends'],
        ]);
        $viewer = createProfileUser();

        // Mutual follow = friends
        UserRelationship::follow($viewer, $profileUser);
        UserRelationship::follow($profileUser, $viewer);

        Livewire::actingAs($viewer)
            ->test(PublicProfile::class, ['user' => $profileUser])
            ->assertSeeHtml('data-profile-area')
            ->assertSeeHtml(__('location.content_area_hub', ['city' => 'Berlin']));
    });

    it('hides the area from a friend under a nobody location setting', function () {
        $berlin = createHubCity('Berlin', 52.5173885, 13.3951309);
        $profileUser = User::factory()->withHomeArea($berlin)->create([
            'profile_complete' => true,
            'privacy_settings' => ['location' => 'nobody'],
        ]);
        $viewer = createProfileUser();
        UserRelationship::follow($viewer, $profileUser);
        UserRelationship::follow($profileUser, $viewer);

        Livewire::actingAs($viewer)
            ->test(PublicProfile::class, ['user' => $profileUser])
            ->assertDontSeeHtml('data-profile-area')
            ->assertDontSeeHtml(__('location.content_area_hub', ['city' => 'Berlin']));
    });

    it('shows the area to its owner whatever the setting', function () {
        $berlin = createHubCity('Berlin', 52.5173885, 13.3951309);
        $profileUser = User::factory()->withHomeArea($berlin)->create([
            'profile_complete' => true,
            'privacy_settings' => ['location' => 'nobody'],
        ]);

        Livewire::actingAs($profileUser)
            ->test(PublicProfile::class, ['user' => $profileUser])
            ->assertSeeHtml('data-profile-area')
            ->assertSeeHtml(__('location.content_area_hub', ['city' => 'Berlin']));
    });

    it('renders no area for a member without one', function () {
        $profileUser = createProfileUser();

        Livewire::test(PublicProfile::class, ['user' => $profileUser])
            ->assertOk()
            ->assertDontSeeHtml('data-profile-area');
    });
});
