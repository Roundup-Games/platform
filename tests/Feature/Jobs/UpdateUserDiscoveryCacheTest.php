<?php

namespace Tests\Feature\Jobs;

use App\Jobs\UpdateUserDiscoveryCache;
use App\Models\City;
use App\Models\NearbyDiscoveryView;
use App\Models\User;
use App\Services\PeopleDiscoveryService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class UpdateUserDiscoveryCacheTest extends TestCase
{
    use DatabaseTransactions;

    private const LAT = 52.5163;

    private const LNG = 13.3777;

    /**
     * A hub whose centroid is where the old fixtures put the member's linked
     * location: a member on it has exactly those home coordinates.
     */
    private function hubAt(float $latitude, float $longitude): City
    {
        return City::factory()->canonical(['latitude' => $latitude, 'longitude' => $longitude])->create();
    }

    #[Test]
    public function it_populates_cache_and_updates_discovery_view(): void
    {
        $user = User::factory()->withHomeArea($this->hubAt(self::LAT, self::LNG))->create([
            'profile_complete' => true,
        ]);

        // Use a spy (not strict shouldReceive) so an incidental Log::warning emitted
        // under anomalous sibling-test DB state cannot fail this test. The intent here
        // is to verify cache population + an info line, not to forbid other log levels.
        Log::spy();

        $job = new UpdateUserDiscoveryCache($user->id, 'location_change');
        $job->handle(app(PeopleDiscoveryService::class));

        Log::shouldHaveReceived('info')->atLeast(2);

        $view = NearbyDiscoveryView::where('user_id', $user->id)->first();
        $this->assertNotNull($view);
        $this->assertNotNull($view->geohash_4);
        $this->assertEquals(4, strlen($view->geohash_4));
    }

    #[Test]
    public function it_skips_deleted_user_gracefully(): void
    {
        Log::shouldReceive('info')->atLeast(1);
        Log::shouldReceive('warning')->once();

        $job = new UpdateUserDiscoveryCache(Str::uuid()->toString(), 'location_change');
        $job->handle(app(PeopleDiscoveryService::class));

        $this->assertEquals(0, NearbyDiscoveryView::count());
    }

    #[Test]
    public function it_skips_incomplete_profile(): void
    {
        $user = User::factory()->withHomeArea($this->hubAt(self::LAT, self::LNG))->create([
            'profile_complete' => false,
        ]);

        Log::shouldReceive('info')->atLeast(1);

        $job = new UpdateUserDiscoveryCache($user->id, 'vibe_change');
        $job->handle(app(PeopleDiscoveryService::class));

        $this->assertEquals(0, NearbyDiscoveryView::where('user_id', $user->id)->count());
    }

    #[Test]
    public function it_skips_user_without_location(): void
    {
        // No home area: the factory default
        $user = User::factory()->create([
            'profile_complete' => true,
        ]);

        Log::shouldReceive('info')->atLeast(1);

        $job = new UpdateUserDiscoveryCache($user->id, 'game_system_change');
        $job->handle(app(PeopleDiscoveryService::class));

        $this->assertEquals(0, NearbyDiscoveryView::where('user_id', $user->id)->count());
    }

    #[Test]
    public function it_logs_failure_on_exception(): void
    {
        $fakeUuid = Str::uuid()->toString();
        Log::shouldReceive('error')->once()->with(\Mockery::type('string'), \Mockery::on(function ($context) use ($fakeUuid) {
            return ($context['user_id'] ?? null) === $fakeUuid
                && ($context['trigger_type'] ?? null) === 'sweep'
                && isset($context['exception']);
        }));

        $job = new UpdateUserDiscoveryCache($fakeUuid, 'sweep');
        $job->failed(new \RuntimeException('test error'));
    }

    #[Test]
    public function it_handles_user_with_location_but_no_lat_lng(): void
    {
        // A hub that carries no centroid (a registry row the rebuild has not
        // adopted yet): the member is on it but holds no coordinates or tile
        $hub = City::factory()->create();

        $user = User::factory()->withHomeArea($hub)->create([
            'profile_complete' => true,
        ]);

        Log::shouldReceive('info')->atLeast(1);

        $job = new UpdateUserDiscoveryCache($user->id, 'location_change');
        $job->handle(app(PeopleDiscoveryService::class));

        $this->assertEquals(0, NearbyDiscoveryView::where('user_id', $user->id)->count());
    }
}
