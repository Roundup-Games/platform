<?php

use App\Models\City;
use App\Models\User;
use App\Services\UserAnonymizationService;

describe('User anonymization', function () {
    it('notAnonymized scope excludes anonymized users', function () {
        $active = User::factory()->create(['name' => 'Active User']);
        $anon = User::factory()->create(['name' => 'Anon User']);
        $anon->forceFill(['anonymized_at' => now()])->saveQuietly();

        $allIds = User::pluck('id');
        $scopedIds = User::notAnonymized()->pluck('id');

        expect($allIds)->toContain($active->id, $anon->id)
            ->and($scopedIds)->toContain($active->id)
            ->and($scopedIds)->not->toContain($anon->id);
    });

    it('isAnonymized returns correct boolean', function () {
        $active = User::factory()->create();
        $anon = User::factory()->create();
        $anon->forceFill(['anonymized_at' => now()])->saveQuietly();

        expect($active->isAnonymized())->toBeFalse()
            ->and($anon->isAnonymized())->toBeTrue();
    });

    it('loads anonymized users normally by default (no global scope)', function () {
        $anon = User::factory()->create();
        $anon->forceFill(['anonymized_at' => now()])->saveQuietly();

        // Without global scope, anonymized users load normally
        $found = User::find($anon->id);
        expect($found)->not->toBeNull()
            ->and($found->id)->toBe($anon->id)
            ->and($found->isAnonymized())->toBeTrue();
    });

    // ── Home area (D351): the row's readers answer a position only for a member who has one ──

    it('leaves an anonymized member with no home area for any reader', function () {
        $hub = City::factory()->canonical()->create();
        $member = User::factory()->withHomeArea($hub, 'u33dc')->create();

        expect($member->hasHomeArea())->toBeTrue();

        app(UserAnonymizationService::class)->anonymize($member);

        $fresh = $member->fresh();

        expect($fresh->isAnonymized())->toBeTrue()
            ->and($fresh->hasHomeArea())->toBeFalse()
            ->and($fresh->geohash4())->toBeNull()
            ->and($fresh->homeCoordinates())->toBeNull()
            ->and($fresh->homeArea())->toBeNull();
    });

    it('answers no position for the residual columns of a deleted hub', function () {
        $hub = City::factory()->canonical()->create();
        $member = User::factory()->withHomeArea($hub)->create();

        expect($member->hasHomeArea())->toBeTrue()
            ->and($member->geohash4())->toBeString()
            ->and($member->homeCoordinates())->toBeArray();

        // An admin deleting the hub nulls home_city_id (ON DELETE SET NULL)
        // and leaves the other home columns on the row.
        $hub->delete();
        $member->refresh();

        expect($member->home_geohash_4)->toBeString()
            ->and($member->home_latitude)->toBeString()
            ->and($member->hasHomeArea())->toBeFalse()
            ->and($member->geohash4())->toBeNull()
            ->and($member->homeCoordinates())->toBeNull()
            ->and($member->homeArea())->toBeNull();
    });

    it('answers no tile or coordinates for a hub that carries no centroid', function () {
        // A legacy registry row: the member belongs to the city but is placed nowhere.
        $legacy = City::factory()->create(['city' => 'Legacy Hub']);
        $member = User::factory()->withHomeArea($legacy)->create();

        expect($member->hasHomeArea())->toBeTrue()
            ->and($member->homeArea()?->cityName())->toBe('Legacy Hub')
            ->and($member->geohash4())->toBeNull()
            ->and($member->homeCoordinates())->toBeNull();
    });
});
