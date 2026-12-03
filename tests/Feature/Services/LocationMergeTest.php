<?php

use App\Models\Campaign;
use App\Models\City;
use App\Models\Event;
use App\Models\Game;
use App\Models\GameSystem;
use App\Models\Location;
use App\Models\User;
use App\Services\LocationMergeService;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    $this->service = app(LocationMergeService::class);
    $this->source = Location::factory()->create(['name' => 'Source Location']);
    $this->target = Location::factory()->create(['name' => 'Target Location']);

    // The source row read past the `unmerged` global scope: a merge must
    // leave a tombstone, and a tombstone is invisible to every default read.
    $this->tombstone = fn (): ?Location => Location::withoutGlobalScope('unmerged')->find($this->source->id);
});

describe('FK reassignment', function () {
    test('merge reassigns games from source to target', function () {
        $game = Game::factory()->create(['location_id' => $this->source->id]);

        $result = $this->service->merge($this->source, $this->target);

        expect($result['games'])->toBe(1);
        expect($game->fresh()->location_id)->toBe($this->target->id);
    });

    test('merge reassigns events from source to target', function () {
        $event = Event::factory()->create(['location_id' => $this->source->id]);

        $result = $this->service->merge($this->source, $this->target);

        expect($result['events'])->toBe(1);
        expect($event->fresh()->location_id)->toBe($this->target->id);
    });

    test('merge reassigns campaigns from source to target', function () {
        $campaign = Campaign::factory()->create([
            'location_id' => $this->source->id,
            'owner_id' => User::factory()->create(),
            'game_system_id' => GameSystem::factory()->create(),
        ]);

        $result = $this->service->merge($this->source, $this->target);

        expect($result['campaigns'])->toBe(1);
        expect($campaign->fresh()->location_id)->toBe($this->target->id);
    });

    test('merge reassigns all FK types together', function () {
        $game = Game::factory()->create(['location_id' => $this->source->id]);
        $event = Event::factory()->create(['location_id' => $this->source->id]);
        $campaign = Campaign::factory()->create([
            'location_id' => $this->source->id,
            'owner_id' => User::factory()->create(),
            'game_system_id' => GameSystem::factory()->create(),
        ]);

        $result = $this->service->merge($this->source, $this->target);

        expect($result)->toBe([
            'source_id' => $this->source->id,
            'target_id' => $this->target->id,
            'games' => 1,
            'events' => 1,
            'campaigns' => 1,
        ]);
    });

    // A member's home area is a hub, not a venue (D351): a member is not a
    // reference a merge moves. The result carries no users count, and a
    // member on the source's hub keeps their area as it is.
    test('merge leaves the members of the source hub where they are', function () {
        $hub = City::factory()->canonical()->create();
        $source = Location::factory()->inCity($hub)->create(['name' => 'Source in hub']);
        $member = User::factory()->withHomeArea($hub, 'u33dc')->create(['home_district' => 'Kreuzberg']);
        // Both sides read from the row, so the set time compares to the second.
        $before = $member->fresh()->only(['home_city_id', 'home_precision', 'home_latitude', 'home_longitude', 'home_geohash_4', 'home_geohash_5', 'home_district', 'home_source', 'home_set_at']);

        $result = $this->service->merge($source, $this->target);

        expect($result)->not->toHaveKey('users')
            ->and($member->fresh()->only(array_keys($before)))->toEqual($before);
    });
});

describe('tombstone', function () {
    test('merge keeps the source as a tombstone pointing at the target instead of deleting it', function () {
        $sourceId = $this->source->id;
        $targetId = $this->target->id;

        $this->service->merge($this->source, $this->target);

        $tombstone = ($this->tombstone)();

        expect($tombstone)->not->toBeNull();
        expect($tombstone->merged_into_id)->toBe($targetId);
        expect($tombstone->isMerged())->toBeTrue();
        expect($tombstone->venueStatus())->toBe('merged');

        // The tombstone is invisible to every default read.
        expect(Location::find($sourceId))->toBeNull();
        expect(Location::whereKey($sourceId)->exists())->toBeFalse();
    });

    test('the tombstone keeps the name and slug it had, so the old venue URL resolves', function () {
        $this->source = Location::factory()->create([
            'name' => 'Old Duplicate',
            'slug' => 'old-duplicate',
        ]);

        $this->service->merge($this->source, $this->target);

        $tombstone = ($this->tombstone)();

        expect($tombstone->name)->toBe('Old Duplicate');
        expect($tombstone->slug)->toBe('old-duplicate');
    });

    test('the in-memory source is a tombstone after the merge', function () {
        $this->service->merge($this->source, $this->target);

        expect($this->source->isMerged())->toBeTrue();
        expect($this->source->merged_into_id)->toBe($this->target->id);
    });

    test('the survivor is intact and still listed', function () {
        $targetId = $this->target->id;

        $this->service->merge($this->source, $this->target);

        $survivor = Location::find($targetId);

        expect($survivor)->not->toBeNull();
        expect($survivor->name)->toBe('Target Location');
        expect($survivor->merged_into_id)->toBeNull();
        expect($survivor->isMerged())->toBeFalse();
    });
});

describe('logging', function () {
    test('merge logs the completed action with source, target and counts', function () {
        Log::spy();

        $this->service->merge($this->source, $this->target);

        // Behavioral backstop: the merge actually ran (source is a tombstone).
        expect(($this->tombstone)())->not->toBeNull();

        Log::shouldHaveReceived('info')
            ->with('Location merge completed', Mockery::on(function ($context) {
                return $context['source_id'] === $this->source->id
                    && $context['target_id'] === $this->target->id
                    && isset($context['counts']);
            }));
    });
});

describe('merge with no dependencies', function () {
    test('clean merge returns zero counts', function () {
        $result = $this->service->merge($this->source, $this->target);

        expect($result['games'])->toBe(0);
        expect($result['events'])->toBe(0);
        expect($result['campaigns'])->toBe(0);
    });
});

describe('transaction safety', function () {
    test('merge is wrapped in a transaction', function () {
        $game = Game::factory()->create(['location_id' => $this->source->id]);
        $sourceId = $this->source->id;

        // Force a failure on the tombstone write — the last step of the
        // transaction — to trigger a rollback.
        Location::saving(function (Location $location) use ($sourceId) {
            if ($location->id === $sourceId) {
                throw new RuntimeException('forced tombstone failure');
            }
        });

        expect(fn () => $this->service->merge($this->source, $this->target))
            ->toThrow(RuntimeException::class);

        // Rollback check: no partial reassignment persisted and the source
        // is not a tombstone.
        $source = Location::find($sourceId);
        expect($source)->not->toBeNull();
        expect($source->merged_into_id)->toBeNull();
        expect($game->fresh()->location_id)->toBe($sourceId);
    });
});

describe('merge guards', function () {
    test('merge rejects merging a location into itself', function () {
        expect(fn () => $this->service->merge($this->source, $this->source))
            ->toThrow(InvalidArgumentException::class, 'Cannot merge a location into itself');
    });

    test('merge rejects a source that is already a tombstone and moves nothing', function () {
        $this->service->merge($this->source, $this->target);

        $other = Location::factory()->create();
        $game = Game::factory()->create(['location_id' => $this->target->id]);

        expect(fn () => $this->service->merge($this->source, $other))
            ->toThrow(InvalidArgumentException::class, 'Cannot merge a location that is already merged');

        // History is not rewritten: the tombstone still resolves to its first survivor.
        expect(($this->tombstone)()->merged_into_id)->toBe($this->target->id);
        expect($game->fresh()->location_id)->toBe($this->target->id);
        expect(Location::find($other->id)->merged_into_id)->toBeNull();
    });

    test('merge rejects a tombstone as the target and moves nothing', function () {
        $this->service->merge($this->source, $this->target);

        $third = Location::factory()->create();
        $game = Game::factory()->create(['location_id' => $third->id]);

        expect(fn () => $this->service->merge($third, $this->source))
            ->toThrow(InvalidArgumentException::class, 'Cannot merge a location into a merged location');

        expect($game->fresh()->location_id)->toBe($third->id);
        expect(Location::find($third->id)->merged_into_id)->toBeNull();
    });
});
