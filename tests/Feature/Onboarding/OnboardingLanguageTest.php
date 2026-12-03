<?php

use App\Enums\ContentLanguage;
use App\Livewire\Onboarding\SetHomeArea;
use App\Models\User;
use Livewire\Livewire;

it('sets preferred_language to De when onboarding with de locale', function () {
    app()->setLocale('de');

    $user = User::factory()->create(['profile_complete' => false]);

    Livewire::actingAs($user)
        ->test(SetHomeArea::class)
        ->dispatch('area-skipped', hintSource: null)
        ->assertRedirect('/de/dashboard');

    expect($user->fresh()->preferred_language)->toBe(ContentLanguage::De);
});
