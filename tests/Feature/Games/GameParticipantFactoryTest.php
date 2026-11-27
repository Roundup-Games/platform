<?php

use App\Enums\AttendanceStatus;
use App\Enums\ParticipantRole;
use App\Enums\ParticipantStatus;
use App\Models\Game;
use App\Models\GameParticipant;
use App\Models\User;

// The participant recipe (M085/S02, D341). A bare row is an approved player
// whose attendance is not resolved: attendance_status stays NULL until a host
// resolves the game, and a case that means an attended row says so through
// the attended() state.

it('seats an approved player whose attendance is not resolved yet', function () {
    $game = Game::factory()->create();
    $user = User::factory()->create();

    $participant = GameParticipant::factory()->for($game)->for($user)->create()->fresh();

    expect($participant->status)->toBe(ParticipantStatus::Approved)
        ->and($participant->role)->toBe(ParticipantRole::Player)
        ->and($participant->attendance_status)->toBeNull()
        ->and($participant->game->is($game))->toBeTrue()
        ->and($participant->user->is($user))->toBeTrue();
});

it('marks the participant as attended through the attended state', function () {
    $participant = GameParticipant::factory()->attended()->create()->fresh();

    expect($participant->attendance_status)->toBe(AttendanceStatus::Attended);
});
