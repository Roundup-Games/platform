<?php

namespace Tests\Feature\Observers;

use App\Enums\VibeFlag;
use App\Jobs\UpdateUserDiscoveryCache;
use App\Livewire\Components\AreaPicker;
use App\Livewire\Onboarding\SetHomeArea;
use App\Livewire\People\PeoplePage;
use App\Livewire\Profile\Show;
use App\Models\City;
use App\Models\GameSystem;
use App\Models\NearbyDiscoveryView;
use App\Models\User;
use App\Models\UserRelationship;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DiscoveryCacheTriggersTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * A complete member whose home area (D351) is a hub whose centroid is
     * where the old fixtures put the linked location.
     */
    private function memberAt(float $latitude, float $longitude): User
    {
        $hub = City::factory()->canonical(['latitude' => $latitude, 'longitude' => $longitude])->create();

        return User::factory()->withHomeArea($hub)->create(['profile_complete' => true]);
    }

    // ── Relationship Triggers ───────────────────────────

    #[Test]
    public function follow_dispatches_discovery_cache_job(): void
    {
        Queue::fake();

        $initiator = User::factory()->create();
        $target = User::factory()->create();

        UserRelationship::follow($initiator, $target);

        Queue::assertPushedOn('discovery', UpdateUserDiscoveryCache::class, function ($job) use ($initiator) {
            return $job->userId === $initiator->id && $job->triggerType === 'follow';
        });
    }

    #[Test]
    public function follow_dispatches_once_per_call(): void
    {
        Queue::fake();

        $initiator = User::factory()->create();
        $target = User::factory()->create();

        UserRelationship::follow($initiator, $target);

        Queue::assertPushed(UpdateUserDiscoveryCache::class, 1);
    }

    #[Test]
    public function unfollow_dispatches_discovery_cache_job(): void
    {
        Queue::fake();

        $initiator = User::factory()->create();
        $target = User::factory()->create();

        // Create the follow first
        UserRelationship::follow($initiator, $target);
        Queue::fake(); // Reset after follow dispatch

        UserRelationship::unfollow($initiator, $target);

        Queue::assertPushedOn('discovery', UpdateUserDiscoveryCache::class, function ($job) use ($initiator) {
            return $job->userId === $initiator->id && $job->triggerType === 'unfollow';
        });
    }

    #[Test]
    public function unfollow_does_not_dispatch_when_no_relationship_existed(): void
    {
        Queue::fake();

        $initiator = User::factory()->create();
        $target = User::factory()->create();

        UserRelationship::unfollow($initiator, $target);

        Queue::assertNotPushed(UpdateUserDiscoveryCache::class);
    }

    #[Test]
    public function block_dispatches_discovery_cache_job_for_both_users(): void
    {
        Queue::fake();

        $initiator = User::factory()->create();
        $target = User::factory()->create();

        UserRelationship::block($initiator, $target);

        Queue::assertPushed(UpdateUserDiscoveryCache::class, 2);

        Queue::assertPushed(UpdateUserDiscoveryCache::class, function ($job) use ($initiator) {
            return $job->userId === $initiator->id && $job->triggerType === 'block';
        });

        Queue::assertPushed(UpdateUserDiscoveryCache::class, function ($job) use ($target) {
            return $job->userId === $target->id && $job->triggerType === 'block';
        });
    }

    #[Test]
    public function unblock_dispatches_discovery_cache_job_for_both_users(): void
    {
        Queue::fake();

        $initiator = User::factory()->create();
        $target = User::factory()->create();

        // Create the block first
        UserRelationship::block($initiator, $target);
        Queue::fake(); // Reset after block dispatches

        UserRelationship::unblock($initiator, $target);

        Queue::assertPushed(UpdateUserDiscoveryCache::class, 2);

        Queue::assertPushed(UpdateUserDiscoveryCache::class, function ($job) use ($initiator) {
            return $job->userId === $initiator->id && $job->triggerType === 'unblock';
        });

        Queue::assertPushed(UpdateUserDiscoveryCache::class, function ($job) use ($target) {
            return $job->userId === $target->id && $job->triggerType === 'unblock';
        });
    }

    #[Test]
    public function unblock_does_not_dispatch_when_no_block_existed(): void
    {
        Queue::fake();

        $initiator = User::factory()->create();
        $target = User::factory()->create();

        UserRelationship::unblock($initiator, $target);

        Queue::assertNotPushed(UpdateUserDiscoveryCache::class);
    }

    // ── Profile Save Triggers ──────────────────────────

    /**
     * Since M086/S04 the profile's area is written by AreaPicker through
     * HomeAreaService, which owns what a change of position triggers; the
     * profile form itself no longer touches a location.
     */
    #[Test]
    public function location_change_on_profile_dispatches_discovery_cache_job(): void
    {
        Queue::fake();

        $user = $this->memberAt(52.5173885, 13.3951309);
        $newHub = City::factory()->canonical(['latitude' => 48.1375, 'longitude' => 11.575])->create();

        Livewire::actingAs($user)
            ->test(AreaPicker::class, ['mode' => 'profile'])
            ->call('change')
            ->call('chooseHub', $newHub->id)
            ->call('confirm');

        Queue::assertPushedOn('discovery', UpdateUserDiscoveryCache::class, function ($job) use ($user) {
            return $job->userId === $user->id && $job->triggerType === 'location_change';
        });
    }

    #[Test]
    public function no_location_change_does_not_dispatch_location_job(): void
    {
        Queue::fake();

        $user = $this->memberAt(52.5173885, 13.3951309);

        // Saving the profile leaves the member's area exactly as it is.
        Livewire::actingAs($user)
            ->test(Show::class)
            ->set('name', 'New Name')
            ->call('saveProfile');

        Queue::assertNotPushed(function (UpdateUserDiscoveryCache $job) {
            return $job->triggerType === 'location_change';
        });
    }

    #[Test]
    public function vibe_change_on_profile_dispatches_discovery_cache_job(): void
    {
        Queue::fake();

        $user = User::factory()->create([
            'profile_complete' => true,
        ]);

        // First save with no vibes, then add a vibe
        Livewire::actingAs($user)
            ->test(Show::class)
            ->set('vibePreferences', [VibeFlag::Atmospheric->value => 'favorite'])
            ->call('savePreferences');

        Queue::assertPushedOn('discovery', UpdateUserDiscoveryCache::class, function ($job) use ($user) {
            return $job->userId === $user->id && $job->triggerType === 'vibe_change';
        });
    }

    #[Test]
    public function game_system_change_on_profile_dispatches_discovery_cache_job(): void
    {
        Queue::fake();

        $user = User::factory()->create([
            'profile_complete' => true,
        ]);

        $gameSystem = GameSystem::factory()->create();

        Livewire::actingAs($user)
            ->test(Show::class)
            ->set('favoriteGameSystemIds', [$gameSystem->id])
            ->call('savePreferences');

        Queue::assertPushedOn('discovery', UpdateUserDiscoveryCache::class, function ($job) use ($user) {
            return $job->userId === $user->id && $job->triggerType === 'game_system_change';
        });
    }

    #[Test]
    public function no_game_system_change_does_not_dispatch_game_system_job(): void
    {
        Queue::fake();

        $gameSystem = GameSystem::factory()->create();
        $user = User::factory()->create(['profile_complete' => true]);
        $user->gameSystemPreferences()->attach($gameSystem, ['preference_type' => 'favorite']);

        Livewire::actingAs($user)
            ->test(Show::class)
            ->set('favoriteGameSystemIds', [$gameSystem->id])
            ->call('savePreferences');

        Queue::assertNotPushed(function (UpdateUserDiscoveryCache $job) {
            return $job->triggerType === 'game_system_change';
        });
    }

    // ── No Change Cases ────────────────────────────────

    #[Test]
    public function no_vibe_change_does_not_dispatch_vibe_job(): void
    {
        Queue::fake();

        $user = User::factory()->create([
            'profile_complete' => true,
        ]);

        // First save: set initial vibes
        $initialVibes = [VibeFlag::Atmospheric->value => 'favorite'];
        Livewire::actingAs($user)
            ->test(Show::class)
            ->set('vibePreferences', $initialVibes)
            ->call('savePreferences');

        Queue::fake(); // Reset after first save

        // Second save: mount loads existing vibes, we set the same, no vibe_change should fire
        Livewire::actingAs($user)
            ->test(Show::class)
            // Don't set vibePreferences — it's already loaded from DB by mount()
            ->call('savePreferences');

        Queue::assertNotPushed(function (UpdateUserDiscoveryCache $job) {
            return $job->triggerType === 'vibe_change';
        });
    }

    // ── Nearby Discovery View Updates ──────────────────

    #[Test]
    public function subsequent_nearby_views_update_timestamp(): void
    {
        $user = $this->memberAt(52.5, 13.3);

        // First view
        $component = Livewire::actingAs($user)
            ->test(PeoplePage::class);
        $component->set('activeTab', 'nearby');
        $component->instance()->nearbyUsers;

        $firstView = NearbyDiscoveryView::where('user_id', $user->id)->first();
        $firstTimestamp = $firstView->last_discovery_view;

        // Advance time and view again
        $this->travel(1)->hour();

        $component2 = Livewire::actingAs($user)
            ->test(PeoplePage::class);
        $component2->set('activeTab', 'nearby');
        $component2->instance()->nearbyUsers;

        $secondView = NearbyDiscoveryView::where('user_id', $user->id)->first();
        $this->assertEquals($firstView->id, $secondView->id, 'Should be the same row');
        $this->assertTrue(
            $secondView->last_discovery_view->gt($firstTimestamp),
            'Timestamp should be updated on subsequent view'
        );
    }

    // ── Onboarding Trigger ─────────────────────────────

    #[Test]
    public function onboarding_completion_dispatches_location_change_job(): void
    {
        Queue::fake();

        $user = User::factory()->create(['profile_complete' => false]);
        $hub = City::factory()->canonical(['latitude' => 52.52, 'longitude' => 13.405])->create();

        // Drive the REAL onboarding flow end-to-end, both halves of it. First
        // the picker's: the real write, through HomeAreaService, which is what
        // dispatches the refresh. A confirm at hub precision makes no geocoder
        // call, so nothing needs stubbing.
        Livewire::actingAs($user)
            ->test(AreaPicker::class, ['mode' => 'onboarding'])
            ->call('chooseHub', $hub->id)
            ->call('confirm')
            ->assertDispatched('area-set', precision: 'hub', source: 'declared', hintSource: null);

        Queue::assertPushedOn('discovery', UpdateUserDiscoveryCache::class, function ($job) use ($user) {
            return $job->userId === (string) $user->id && $job->triggerType === 'location_change';
        });

        // Then the page's: it finishes onboarding on the relayed event and adds
        // no second refresh of its own — the picker's write is still the only push.
        Livewire::actingAs($user)
            ->test(SetHomeArea::class)
            ->dispatch('area-set', precision: 'hub', source: 'declared', hintSource: null)
            ->assertRedirect('/en/dashboard');

        Queue::assertPushed(UpdateUserDiscoveryCache::class, 1);
        $this->assertTrue($user->fresh()->profile_complete);
    }

    #[Test]
    public function skipping_the_area_screen_dispatches_no_location_change_job(): void
    {
        Queue::fake();

        $user = User::factory()->create(['profile_complete' => false]);

        Livewire::actingAs($user)
            ->test(SetHomeArea::class)
            ->dispatch('area-skipped', hintSource: null)
            ->assertRedirect('/en/dashboard');

        // A skipper has no position to refresh.
        Queue::assertNotPushed(UpdateUserDiscoveryCache::class);
        $this->assertFalse($user->fresh()->hasHomeArea());
    }

    // ── Nearby Tab View Tracking ───────────────────────

    #[Test]
    public function viewing_nearby_tab_upserts_discovery_view_timestamp(): void
    {
        $user = $this->memberAt(52.5, 13.3);

        $this->assertDatabaseMissing('nearby_discovery_views', [
            'user_id' => $user->id,
        ]);

        // Access the nearbyUsers computed property via the component
        $component = Livewire::actingAs($user)
            ->test(PeoplePage::class);

        $component->set('activeTab', 'nearby');

        // Access the computed property directly which triggers the view tracking
        $component->instance()->nearbyUsers;

        $this->assertDatabaseHas('nearby_discovery_views', [
            'user_id' => $user->id,
        ]);

        $view = NearbyDiscoveryView::where('user_id', $user->id)->first();
        $this->assertNotNull($view->last_discovery_view);
    }

    #[Test]
    public function nearby_tab_view_does_not_dispatch_tab_view_triggered_job(): void
    {
        Queue::fake();

        $user = $this->memberAt(52.5, 13.3);

        $component = Livewire::actingAs($user)
            ->test(PeoplePage::class);

        $component->set('activeTab', 'nearby');
        $component->instance()->nearbyUsers;

        // The nearbyUsers computed may dispatch a cache_miss_refresh job via the service,
        // but it should never dispatch with trigger_type 'tab_view'
        Queue::assertNotPushed(function (UpdateUserDiscoveryCache $job) {
            return $job->triggerType === 'tab_view';
        });
    }
}
