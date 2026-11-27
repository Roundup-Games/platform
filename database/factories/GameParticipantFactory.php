<?php

namespace Database\Factories;

use App\Enums\AttendanceStatus;
use App\Enums\ParticipantStatus;
use App\Models\Game;
use App\Models\GameParticipant;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GameParticipant>
 */
class GameParticipantFactory extends Factory
{
    protected $model = GameParticipant::class;

    public function definition(): array
    {
        return [
            'game_id' => Game::factory(),
            'user_id' => User::factory(),
            'role' => 'player',
            'status' => ParticipantStatus::Approved,
        ];
    }

    /**
     * A participant waiting in the FIFO waitlist queue.
     *
     * Stamps waitlisted_at — WaitlistService::getWaitlistPosition orders the
     * queue by it, and rows with status Waitlisted but a null timestamp make
     * the position comparison fail on Postgres.
     */
    public function waitlisted(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => ParticipantStatus::Waitlisted,
            'waitlisted_at' => now(),
        ]);
    }

    /**
     * A participant recorded as attended.
     *
     * Deliberately not the default: the table leaves attendance_status NULL
     * until a host resolves the game, and AttendanceResolutionService and
     * DashboardEstablishedService both read NULL as "not resolved yet". Say
     * ->attended() wherever the case means a row that attended.
     */
    public function attended(): static
    {
        return $this->state(fn (array $attributes) => [
            'attendance_status' => AttendanceStatus::Attended,
        ]);
    }
}
