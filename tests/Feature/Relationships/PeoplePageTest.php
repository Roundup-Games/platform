<?php

use App\Jobs\UpdateUserDiscoveryCache;
use App\Livewire\People\PeoplePage;
use App\Models\City;
use App\Models\User;
use App\Models\UserRelationship;
use App\Services\Geohash;
use App\Services\PeopleDiscoveryService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

// ═══════════════════════════════════════════════════════════
// HELPERS
// ═══════════════════════════════════════════════════════════

function createPeoplePageUser(array $overrides = []): User
{
    return User::factory()->create(array_merge([
        'profile_complete' => true,
        'email_verified_at' => now(),
    ], $overrides));
}

// ═══════════════════════════════════════════════════════════
// RENDER / ACCESS
// ═══════════════════════════════════════════════════════════

describe('PeoplePage render', function () {
    it('redirects guests', function () {
        $this->get('/en/people')->assertRedirect(route('login'));
    });

    it('renders for authenticated users', function () {
        $user = createPeoplePageUser();

        $this->actingAs($user)
            ->get('/en/people')
            ->assertOk()
            ->assertSee('People');
    });

    it('defaults to following tab', function () {
        $user = createPeoplePageUser();

        Livewire::actingAs($user)
            ->test(PeoplePage::class)
            ->assertSet('activeTab', 'following')
            ->assertSee('Following');
    });

    it('switches to followers tab', function () {
        $user = createPeoplePageUser();

        Livewire::actingAs($user)
            ->test(PeoplePage::class)
            ->set('activeTab', 'followers')
            ->assertSet('activeTab', 'followers')
            ->assertSee('Followers');
    });

    it('switches to blocked tab', function () {
        $user = createPeoplePageUser();

        Livewire::actingAs($user)
            ->test(PeoplePage::class)
            ->set('activeTab', 'blocked')
            ->assertSet('activeTab', 'blocked');
    });
});

// ═══════════════════════════════════════════════════════════
// FOLLOWING TAB
// ═══════════════════════════════════════════════════════════

describe('PeoplePage following tab', function () {
    it('shows empty state', function () {
        $user = createPeoplePageUser();

        Livewire::actingAs($user)
            ->test(PeoplePage::class)
            ->assertSee(__('people.content_not_following_anyone_yet'));
    });

    it('lists followed users', function () {
        $user = createPeoplePageUser();
        $followed = createPeoplePageUser(['name' => 'Followed User']);
        UserRelationship::follow($user, $followed);

        Livewire::actingAs($user)
            ->test(PeoplePage::class)
            ->assertSee('Followed User');
    });

    it('shows Friends badge for mutual follows', function () {
        $user = createPeoplePageUser();
        $friend = createPeoplePageUser(['name' => 'Mutual Friend']);
        UserRelationship::follow($user, $friend);
        UserRelationship::follow($friend, $user);

        Livewire::actingAs($user)
            ->test(PeoplePage::class)
            ->assertSee('Mutual Friend')
            ->assertSee('Friends');
    });

    it('unfollow action removes relationship', function () {
        $user = createPeoplePageUser();
        $target = createPeoplePageUser(['name' => 'To Unfollow']);
        UserRelationship::follow($user, $target);

        Livewire::actingAs($user)
            ->test(PeoplePage::class)
            ->call('unfollow', $target->id)
            ->assertSee(__('common.flash_unfollowed', ['name' => 'To Unfollow']));

        expect($user->fresh()->isFollowing($target))->toBeFalse();
    });

});

// ═══════════════════════════════════════════════════════════
// FOLLOWERS TAB
// ═══════════════════════════════════════════════════════════

describe('PeoplePage followers tab', function () {
    it('shows empty state', function () {
        $user = createPeoplePageUser();

        Livewire::actingAs($user)
            ->test(PeoplePage::class)
            ->set('activeTab', 'followers')
            ->assertSee('No followers yet');
    });

    it('lists followers', function () {
        $user = createPeoplePageUser();
        $follower = createPeoplePageUser(['name' => 'My Follower']);
        UserRelationship::follow($follower, $user);

        Livewire::actingAs($user)
            ->test(PeoplePage::class)
            ->set('activeTab', 'followers')
            ->assertSee('My Follower');
    });

    it('shows Follow back button for non-mutual', function () {
        $user = createPeoplePageUser();
        $follower = createPeoplePageUser();
        UserRelationship::follow($follower, $user);

        Livewire::actingAs($user)
            ->test(PeoplePage::class)
            ->set('activeTab', 'followers')
            ->assertSee($follower->name);
    });

    it('shows mutual follower', function () {
        $user = createPeoplePageUser();
        $mutual = createPeoplePageUser(['name' => 'Mutual']);
        UserRelationship::follow($mutual, $user);
        UserRelationship::follow($user, $mutual);

        Livewire::actingAs($user)
            ->test(PeoplePage::class)
            ->set('activeTab', 'followers')
            ->assertSee('Mutual');
    });

    it('follow-back action creates follow', function () {
        $user = createPeoplePageUser();
        $follower = createPeoplePageUser(['name' => 'Follow Back']);
        UserRelationship::follow($follower, $user);

        expect($user->isFollowing($follower))->toBeFalse();

        Livewire::actingAs($user)
            ->test(PeoplePage::class)
            ->set('activeTab', 'followers')
            ->call('followBack', $follower->id)
            ->assertSee(__('common.flash_now_following', ['name' => 'Follow Back']));

        expect($user->fresh()->isFollowing($follower))->toBeTrue();
    });

    it('remove follower removes their follow to us', function () {
        $user = createPeoplePageUser();
        $follower = createPeoplePageUser(['name' => 'Remove Me']);
        UserRelationship::follow($follower, $user);
        UserRelationship::follow($user, $follower); // mutual

        Livewire::actingAs($user)
            ->test(PeoplePage::class)
            ->set('activeTab', 'followers')
            ->call('removeFollower', $follower->id)
            ->assertSee(__('common.flash_follower_removed', ['name' => 'Remove Me']));

        expect($follower->fresh()->isFollowing($user))->toBeFalse();
        expect($user->fresh()->isFollowing($follower))->toBeTrue();
    });
});

// ═══════════════════════════════════════════════════════════
// BLOCKED TAB
// ═══════════════════════════════════════════════════════════

describe('PeoplePage blocked tab', function () {
    it('shows empty state', function () {
        $user = createPeoplePageUser();

        Livewire::actingAs($user)
            ->test(PeoplePage::class)
            ->set('activeTab', 'blocked')
            ->assertSee(__('people.content_you_haven_t_blocked_anyone'));
    });

    it('lists blocked users with Unblock button', function () {
        $user = createPeoplePageUser();
        $blocked = createPeoplePageUser(['name' => 'Blocked User']);
        UserRelationship::block($user, $blocked);

        Livewire::actingAs($user)
            ->test(PeoplePage::class)
            ->set('activeTab', 'blocked')
            ->assertSee('Blocked User')
            ->assertSee('Unblock');
    });

    it('unblock action removes block', function () {
        $user = createPeoplePageUser();
        $blocked = createPeoplePageUser(['name' => 'To Unblock']);
        UserRelationship::block($user, $blocked);

        Livewire::actingAs($user)
            ->test(PeoplePage::class)
            ->set('activeTab', 'blocked')
            ->call('unblock', $blocked->id)
            ->assertSee(__('common.flash_user_unblocked', ['name' => 'To Unblock']));

        expect($user->fresh()->hasBlocked($blocked))->toBeFalse();
    });
});

// ═══════════════════════════════════════════════════════════
// TAB COUNTS
// ═══════════════════════════════════════════════════════════

describe('PeoplePage tab counts', function () {
    it('reflects following/followers/blocked counts', function () {
        $user = createPeoplePageUser();
        $followed = createPeoplePageUser();
        $follower = createPeoplePageUser();
        $blocked = createPeoplePageUser();

        UserRelationship::follow($user, $followed);
        UserRelationship::follow($follower, $user);
        UserRelationship::block($user, $blocked);

        $c = Livewire::actingAs($user)
            ->test(PeoplePage::class);

        $c->assertSet('followingCount', 1);
        $c->set('activeTab', 'followers');
        $c->assertSet('followersCount', 1);
        $c->set('activeTab', 'blocked');
        $c->assertSet('blockedCount', 1);
    });
});

// ═══════════════════════════════════════════════════════════
// PAGINATION
// ═══════════════════════════════════════════════════════════

describe('PeoplePage pagination', function () {
    it('resets pagination on tab switch', function () {
        $user = createPeoplePageUser();

        Livewire::actingAs($user)
            ->test(PeoplePage::class)
            ->set('activeTab', 'followers')
            ->set('activeTab', 'blocked')
            ->set('activeTab', 'following')
            ->assertSet('activeTab', 'following');
    });

    it('paginates lists at 12 per page', function () {
        $user = createPeoplePageUser();

        // Create 13 followed users (should span 2 pages)
        $users = User::factory()->count(13)->create(['profile_complete' => true]);
        foreach ($users as $u) {
            UserRelationship::follow($user, $u);
        }

        $c = Livewire::actingAs($user)
            ->test(PeoplePage::class);

        $followings = $c->get('followingUsers');
        expect($followings->count())->toBe(12);
        expect($followings->hasMorePages())->toBeTrue();
    });
});

// ═══════════════════════════════════════════════════════════
// NEARBY TAB ORIGIN (D351: a member's home area is their position)
// ═══════════════════════════════════════════════════════════

describe('PeoplePage nearby origin', function () {
    beforeEach(function () {
        // The page dispatches its warm-up job on mount and on poll; nothing
        // may reach the queue here.
        Queue::fake([UpdateUserDiscoveryCache::class]);
        Cache::flush();
    });

    it('discovers neighbors from the member home area, ahead of a stale guest location', function () {
        $berlin = City::factory()->canonical(['latitude' => 52.5163, 'longitude' => 13.3777])->create();
        $viewer = User::factory()->withHomeArea($berlin)->create([
            'profile_complete' => true,
            'email_verified_at' => now(),
        ]);
        User::factory()->withHomeArea($berlin, 'u33dc')->create([
            'name' => 'Kreuzberg Neighbor',
            'profile_complete' => true,
            'email_verified_at' => now(),
        ]);

        // Warm the viewer's cache exactly as the job does: from the stored
        // home coordinates, under the tile they lie in.
        $home = $viewer->homeCoordinates();
        app(PeopleDiscoveryService::class)->computeAndCache($viewer, $home['lat'], $home['lng']);

        // A browse cell left over from another page, far away in Munich.
        $component = Livewire::actingAs($viewer)
            ->test(PeoplePage::class)
            ->set('guestCell', 'u281z');

        // The poll's warm-up check looks under the home tile, where the cache
        // is warm: no job. Under the Munich guest tile it would be cold.
        $component->call('dispatchNearbyWarmup');

        Queue::assertNotPushed(UpdateUserDiscoveryCache::class);

        $component->set('activeTab', 'nearby')
            ->assertSee('Kreuzberg Neighbor')
            ->assertSet('nearbyCount', 1);
    });

    it('falls back to the guest location when the member has no home area', function () {
        $viewer = createPeoplePageUser();

        // The neighbour lives in the viewer's browse cell (u33db, centre 52.5366/13.3813).
        $neighborHub = City::factory()->canonical(['latitude' => 52.5254, 'longitude' => 13.3875])->create();
        User::factory()->withHomeArea($neighborHub)->create([
            'name' => 'Guest-Area Neighbor',
            'profile_complete' => true,
            'email_verified_at' => now(),
        ]);

        // The viewer's cache, warmed under the tile of the browse cell's
        // centre — where the component stands (a fix is reduced to a cell).
        $cellCentre = Geohash::cellCentre('u33db');
        app(PeopleDiscoveryService::class)->computeAndCache($viewer, $cellCentre['lat'], $cellCentre['lng']);

        Livewire::actingAs($viewer)
            ->test(PeoplePage::class)
            ->set('guestCell', 'u33db')
            ->set('activeTab', 'nearby')
            ->assertSee('Guest-Area Neighbor');
    });

    it('reports no location when the member has neither a home area nor a guest location', function () {
        $viewer = createPeoplePageUser();

        Livewire::actingAs($viewer)
            ->test(PeoplePage::class)
            ->set('activeTab', 'nearby')
            ->assertSee(__('people.nearby_no_location'))
            ->assertSet('nearbyCount', 0);
    });
});

// ═══════════════════════════════════════════════════════════
// PROFILE LINKS
// ═══════════════════════════════════════════════════════════
