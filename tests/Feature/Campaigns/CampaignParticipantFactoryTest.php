<?php

use App\Enums\ParticipantRole;
use App\Enums\ParticipantStatus;
use App\Models\Campaign;
use App\Models\CampaignParticipant;
use App\Models\User;

// The campaign participant recipe (M085/S03, D342). A bare row is an approved
// player member — the pair every hand-rolled create under tests/ used to
// restate by hand before the rows moved to the factory.

it('seats an approved player member', function () {
    $campaign = Campaign::factory()->create();
    $user = User::factory()->create();

    $participant = CampaignParticipant::factory()->for($campaign)->for($user)->create()->fresh();

    expect($participant->status)->toBe(ParticipantStatus::Approved)
        ->and($participant->role)->toBe(ParticipantRole::Player)
        ->and($participant->campaign->is($campaign))->toBeTrue()
        ->and($participant->user->is($user))->toBeTrue();
});
