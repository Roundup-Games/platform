<?php

use App\Enums\GameStatus;
use App\Enums\ParticipantRole;
use App\Enums\ParticipantStatus;
use App\Livewire\Games\GamesPage;
use App\Models\Game;
use App\Models\GameParticipant;
use App\Models\User;
use App\Models\UserRelationship;
use App\Notifications\EntityCompleted;
use App\Services\AttendanceService;
use App\Services\OwnerParticipantService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\get;

// ── Helpers ──────────────────────────────────────────────

function gamesPageCreateUser(array $overrides = []): User
{
    return User::factory()->create(['profile_complete' => true, ...$overrides]);
}

function gamesPageCreateGame(array $overrides = []): Game
{
    return Game::factory()->create($overrides);
}

// ═══════════════════════════════════════════════════════════
// GUEST REDIRECT
// ═══════════════════════════════════════════════════════════

describe('GamesPage — Guest Access', function () {
    it('permanently redirects guests from /games to /dashboard/games', function () {
        get('/en/games')
            ->assertStatus(301)->assertRedirect('/en/dashboard/games');
    });
});

// ═══════════════════════════════════════════════════════════
// MY GAMES — OWNED GAMES DISPLAY
// ═══════════════════════════════════════════════════════════

describe('GamesPage — My Games Display', function () {
    it('shows owned games with name', function () {
        $user = gamesPageCreateUser();
        $game = gamesPageCreateGame(['owner_id' => $user->id, 'name' => ['en' => 'Test Game Session']]);

        actingAs($user)
            ->get('/en/dashboard/games')
            ->assertSee('Test Game Session');
    });
});

// ═══════════════════════════════════════════════════════════
// CANCEL GAME ACTION
// ═══════════════════════════════════════════════════════════

describe('GamesPage — Cancel Game Action', function () {
    it('cancels a scheduled game', function () {
        $user = gamesPageCreateUser();
        $game = gamesPageCreateGame(['owner_id' => $user->id, 'status' => 'scheduled']);

        Livewire\Livewire::actingAs($user)
            ->test(GamesPage::class)
            ->call('cancelGame', $game->id);

        assertDatabaseHas('games', [
            'id' => $game->id,
            'status' => 'canceled',
        ]);
    });

    it('cannot cancel already canceled game', function () {
        $user = gamesPageCreateUser();
        $game = gamesPageCreateGame(['owner_id' => $user->id, 'status' => 'canceled']);

        $component = Livewire\Livewire::actingAs($user)
            ->test(GamesPage::class)
            ->call('cancelGame', $game->id);

        // Status stays canceled
        assertDatabaseHas('games', [
            'id' => $game->id,
            'status' => 'canceled',
        ]);

        // Error flash should be set
        $component->assertSee(__('games.error_game_not_scheduled'));
    });

    it('cannot cancel a completed game', function () {
        $user = gamesPageCreateUser();
        $game = gamesPageCreateGame(['owner_id' => $user->id, 'status' => 'completed']);

        $component = Livewire\Livewire::actingAs($user)
            ->test(GamesPage::class)
            ->call('cancelGame', $game->id);

        assertDatabaseHas('games', [
            'id' => $game->id,
            'status' => 'completed',
        ]);

        $component->assertSee(__('games.error_game_not_scheduled'));
    });

    it('denies cancel by non-owner', function () {
        $owner = gamesPageCreateUser();
        $other = gamesPageCreateUser();
        $game = gamesPageCreateGame(['owner_id' => $owner->id, 'status' => 'scheduled']);

        Livewire\Livewire::actingAs($other)
            ->test(GamesPage::class)
            ->call('cancelGame', $game->id)
            ->assertStatus(403);

        assertDatabaseHas('games', [
            'id' => $game->id,
            'status' => 'scheduled',
        ]);
    });

    it('cancels once when a second request overlaps the first: no second offence, no second notice', function () {
        // Livewire queues actions within one component, but the board open in
        // two tabs is two components: both requests can read "still scheduled"
        // before either writes. A late cancel with a roster records a host
        // offence, and the flip was not decided under the game row's lock.
        $user = gamesPageCreateUser();
        $game = gamesPageCreateGame([
            'owner_id' => $user->id,
            'status' => 'scheduled',
            'date_time' => now()->addHours(12),
        ]);
        app(OwnerParticipantService::class)->ensureOwnerParticipant($game);
        GameParticipant::factory()->create([
            'game_id' => $game->id,
            'user_id' => gamesPageCreateUser()->id,
            'status' => ParticipantStatus::Approved->value,
        ]);
        Notification::fake();

        $component = Livewire\Livewire::actingAs($user)->test(GamesPage::class);

        // The other tab's cancel commits right after this request has read the
        // game: hooked on that read.
        $overlapped = false;
        DB::listen(function ($query) use (&$overlapped, $game): void {
            if ($overlapped || ! str_starts_with($query->sql, 'select * from "games" where')) {
                return;
            }

            $overlapped = true;
            $otherTab = $game->fresh();
            $otherTab->status = GameStatus::Canceled->value;
            $otherTab->save();
            app(AttendanceService::class)->recordHostCancellationOffence($otherTab);
        });

        $component->call('cancelGame', $game->id);

        expect($overlapped)->toBeTrue()
            ->and($game->fresh()->attendanceReports()->count())->toBe(1);

        // The request that lost the race tells nobody and reports why.
        Notification::assertNothingSent();
        $component->assertSee(__('games.error_game_not_scheduled'))
            ->assertDontSee(__('games.flash_game_canceled'));
    });
});

// ═══════════════════════════════════════════════════════════
// COMPLETE GAME ACTION
// ═══════════════════════════════════════════════════════════

describe('GamesPage — Complete Game Action', function () {
    it('completes a scheduled game', function () {
        $user = gamesPageCreateUser();
        $game = gamesPageCreateGame(['owner_id' => $user->id, 'status' => 'scheduled']);

        $component = Livewire\Livewire::actingAs($user)
            ->test(GamesPage::class)
            ->call('completeGame', $game->id);

        assertDatabaseHas('games', [
            'id' => $game->id,
            'status' => 'completed',
        ]);

        $component->assertSee(__('games.flash_game_completed'));
    });

    it('cannot complete already canceled game', function () {
        $user = gamesPageCreateUser();
        $game = gamesPageCreateGame(['owner_id' => $user->id, 'status' => 'canceled']);

        $component = Livewire\Livewire::actingAs($user)
            ->test(GamesPage::class)
            ->call('completeGame', $game->id);

        assertDatabaseHas('games', [
            'id' => $game->id,
            'status' => 'canceled',
        ]);

        $component->assertSee(__('games.error_game_not_scheduled'));
    });

    it('cannot complete already completed game', function () {
        $user = gamesPageCreateUser();
        $game = gamesPageCreateGame(['owner_id' => $user->id, 'status' => 'completed']);

        $component = Livewire\Livewire::actingAs($user)
            ->test(GamesPage::class)
            ->call('completeGame', $game->id);

        assertDatabaseHas('games', [
            'id' => $game->id,
            'status' => 'completed',
        ]);

        $component->assertSee(__('games.error_game_not_scheduled'));
    });

    it('denies complete by non-owner', function () {
        $owner = gamesPageCreateUser();
        $other = gamesPageCreateUser();
        $game = gamesPageCreateGame(['owner_id' => $owner->id, 'status' => 'scheduled']);

        Livewire\Livewire::actingAs($other)
            ->test(GamesPage::class)
            ->call('completeGame', $game->id)
            ->assertStatus(403);

        assertDatabaseHas('games', [
            'id' => $game->id,
            'status' => 'scheduled',
        ]);
    });

    it('completes once when a second request overlaps the first: the loser notifies nobody', function () {
        $owner = gamesPageCreateUser();
        $game = gamesPageCreateGame(['owner_id' => $owner->id, 'status' => 'scheduled']);
        $player = gamesPageCreateUser();
        GameParticipant::factory()->create([
            'game_id' => $game->id,
            'user_id' => $player->id,
            'status' => ParticipantStatus::Approved->value,
        ]);
        Notification::fake();

        $component = Livewire\Livewire::actingAs($owner)->test(GamesPage::class);

        // The other tab's completion commits right after this request has read
        // the game as scheduled: hooked on that read.
        $overlapped = false;
        DB::listen(function ($query) use (&$overlapped, $game): void {
            if ($overlapped || ! str_starts_with($query->sql, 'select * from "games" where')) {
                return;
            }

            $overlapped = true;
            $otherTab = $game->fresh();
            $otherTab->status = GameStatus::Completed->value;
            $otherTab->save();
            app(AttendanceService::class)->handleGameCompletion($otherTab);
        });

        $component->call('completeGame', $game->id);

        expect($overlapped)->toBeTrue()
            ->and($game->fresh()->status)->toBe(GameStatus::Completed);

        // The request that lost the race sends no completion notice and
        // reports why. (The first request's own completion may post an
        // epilogue bulletin — that is not this request's doing.)
        Notification::assertNotSentTo($player, EntityCompleted::class);
        $component->assertSee(__('games.error_game_not_scheduled'))
            ->assertDontSee(__('games.flash_game_completed'));
    });
});

// ═══════════════════════════════════════════════════════════
// GAMES I'M IN — DISPLAY
// ═══════════════════════════════════════════════════════════

describe('GamesPage — Games I\'m In Display', function () {
    it('shows games where user is an approved player', function () {
        $user = gamesPageCreateUser();
        $owner = gamesPageCreateUser();
        $game = gamesPageCreateGame(['owner_id' => $owner->id, 'name' => ['en' => 'Joined Game']]);

        GameParticipant::create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'role' => ParticipantRole::Player->value,
            'status' => ParticipantStatus::Approved->value,
        ]);

        actingAs($user)
            ->get('/en/dashboard/games')
            ->assertSee('Joined Game');
    });

    it('shows owned games in the upcoming hosting section', function () {
        $user = gamesPageCreateUser();
        $game = gamesPageCreateGame(['owner_id' => $user->id, 'name' => ['en' => 'My Own Game']]);

        // The owned game appears in the 'Upcoming — you\'re hosting' section...
        actingAs($user)
            ->get('/en/dashboard/games')
            ->assertSee('My Own Game')
            ->assertSee(__('games.heading_upcoming_hosting'));
    });
});

// ═══════════════════════════════════════════════════════════
// OPEN INVITATIONS — DISPLAY
// ═══════════════════════════════════════════════════════════

describe('GamesPage — Open Invitations Display', function () {
    it('hides section when no pending invitations', function () {
        $user = gamesPageCreateUser();

        actingAs($user)
            ->get('/en/dashboard/games')
            ->assertDontSee(__('common.heading_open_invitations'));
    });

    it('shows section heading when invitations exist', function () {
        $user = gamesPageCreateUser();
        $owner = gamesPageCreateUser();
        $game = gamesPageCreateGame(['owner_id' => $owner->id, 'name' => ['en' => 'Invite Game']]);

        GameParticipant::create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'role' => ParticipantRole::Invited->value,
            'status' => ParticipantStatus::Pending->value,
        ]);

        actingAs($user)
            ->get('/en/dashboard/games')
            ->assertSee(__('common.heading_open_invitations'));
    });

    it('shows game name for pending invitations', function () {
        $user = gamesPageCreateUser();
        $owner = gamesPageCreateUser();
        $game = gamesPageCreateGame(['owner_id' => $owner->id, 'name' => ['en' => 'Invite Me Game']]);

        GameParticipant::create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'role' => ParticipantRole::Invited->value,
            'status' => ParticipantStatus::Pending->value,
        ]);

        actingAs($user)
            ->get('/en/dashboard/games')
            ->assertSee('Invite Me Game');
    });

    it('shows accept and decline buttons for invitations', function () {
        $user = gamesPageCreateUser();
        $owner = gamesPageCreateUser();
        $game = gamesPageCreateGame(['owner_id' => $owner->id]);

        GameParticipant::create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'role' => ParticipantRole::Invited->value,
            'status' => ParticipantStatus::Pending->value,
        ]);

        actingAs($user)
            ->get('/en/dashboard/games')
            ->assertSee(__('common.action_accept_invitation'))
            ->assertSee(__('common.action_decline'));
    });
});

// ═══════════════════════════════════════════════════════════
// ACCEPT INVITATION ACTION
// ═══════════════════════════════════════════════════════════

describe('GamesPage — Accept Invitation Action', function () {
    it('accepts a pending invitation', function () {
        $user = gamesPageCreateUser();
        $owner = gamesPageCreateUser();
        $game = gamesPageCreateGame(['owner_id' => $owner->id, 'max_players' => 4]);

        $participant = GameParticipant::create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'role' => ParticipantRole::Invited->value,
            'status' => ParticipantStatus::Pending->value,
        ]);

        $component = Livewire\Livewire::actingAs($user)
            ->test(GamesPage::class)
            ->call('acceptInvitation', $participant->id);

        assertDatabaseHas('game_participants', [
            'id' => $participant->id,
            'role' => ParticipantRole::Player->value,
            'status' => ParticipantStatus::Approved->value,
        ]);

        // Flash message is set via session()->flash() and rendered on next page load,
        // not in the Livewire component itself — DB state confirms the action succeeded.
        // Flash coverage is verified through the translation key existing (tested elsewhere).
    });

    it('rejects accepting another users invitation', function () {
        $user = gamesPageCreateUser();
        $other = gamesPageCreateUser();
        $owner = gamesPageCreateUser();
        $game = gamesPageCreateGame(['owner_id' => $owner->id]);

        $participant = GameParticipant::create([
            'game_id' => $game->id,
            'user_id' => $other->id,
            'role' => ParticipantRole::Invited->value,
            'status' => ParticipantStatus::Pending->value,
        ]);

        $component = Livewire\Livewire::actingAs($user)
            ->test(GamesPage::class)
            ->call('acceptInvitation', $participant->id);

        // Status should remain unchanged
        assertDatabaseHas('game_participants', [
            'id' => $participant->id,
            'role' => ParticipantRole::Invited->value,
            'status' => ParticipantStatus::Pending->value,
        ]);

        // Flash error is session-based — DB state confirms the invitation was rejected.
    });

    it('rejects accepting when game is full', function () {
        $user = gamesPageCreateUser();
        $owner = gamesPageCreateUser();
        $game = gamesPageCreateGame(['owner_id' => $owner->id, 'max_players' => 2]);

        // Fill the game: owner participant + one filler = max_players(2)
        GameParticipant::create([
            'game_id' => $game->id,
            'user_id' => $owner->id,
            'role' => ParticipantRole::Owner->value,
            'status' => ParticipantStatus::Approved->value,
        ]);
        GameParticipant::create([
            'game_id' => $game->id,
            'user_id' => gamesPageCreateUser()->id,
            'role' => ParticipantRole::Player->value,
            'status' => ParticipantStatus::Approved->value,
        ]);

        $participant = GameParticipant::create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'role' => ParticipantRole::Invited->value,
            'status' => ParticipantStatus::Pending->value,
        ]);

        $component = Livewire\Livewire::actingAs($user)
            ->test(GamesPage::class)
            ->call('acceptInvitation', $participant->id);

        // Game is full — participant should be waitlisted, with role converted
        // from Invited to Player (the accept-overflow path converts role).
        assertDatabaseHas('game_participants', [
            'id' => $participant->id,
            'role' => ParticipantRole::Player->value,
            'status' => ParticipantStatus::Waitlisted->value,
        ]);
    });

    it('allows accepting when game has no effective max_players limit', function () {
        $user = gamesPageCreateUser();
        $owner = gamesPageCreateUser();
        $game = gamesPageCreateGame(['owner_id' => $owner->id, 'max_players' => 999]);

        $participant = GameParticipant::create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'role' => ParticipantRole::Invited->value,
            'status' => ParticipantStatus::Pending->value,
        ]);

        Livewire\Livewire::actingAs($user)
            ->test(GamesPage::class)
            ->call('acceptInvitation', $participant->id);

        assertDatabaseHas('game_participants', [
            'id' => $participant->id,
            'role' => ParticipantRole::Player->value,
            'status' => ParticipantStatus::Approved->value,
        ]);
    });

    it('allows accepting when game still has capacity', function () {
        $user = gamesPageCreateUser();
        $owner = gamesPageCreateUser();
        $game = gamesPageCreateGame(['owner_id' => $owner->id, 'max_players' => 4]);

        // Add 2 approved players (owner is implicit, so total = 3, room for 1 more)
        GameParticipant::create([
            'game_id' => $game->id,
            'user_id' => gamesPageCreateUser()->id,
            'role' => ParticipantRole::Player->value,
            'status' => ParticipantStatus::Approved->value,
        ]);
        GameParticipant::create([
            'game_id' => $game->id,
            'user_id' => gamesPageCreateUser()->id,
            'role' => ParticipantRole::Player->value,
            'status' => ParticipantStatus::Approved->value,
        ]);

        $participant = GameParticipant::create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'role' => ParticipantRole::Invited->value,
            'status' => ParticipantStatus::Pending->value,
        ]);

        Livewire\Livewire::actingAs($user)
            ->test(GamesPage::class)
            ->call('acceptInvitation', $participant->id);

        assertDatabaseHas('game_participants', [
            'id' => $participant->id,
            'role' => ParticipantRole::Player->value,
            'status' => ParticipantStatus::Approved->value,
        ]);
    });
});

// ═══════════════════════════════════════════════════════════
// DECLINE INVITATION ACTION
// ═══════════════════════════════════════════════════════════

describe('GamesPage — Decline Invitation Action', function () {
    it('declines a pending invitation', function () {
        $user = gamesPageCreateUser();
        $owner = gamesPageCreateUser();
        $game = gamesPageCreateGame(['owner_id' => $owner->id]);

        $participant = GameParticipant::create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'role' => ParticipantRole::Invited->value,
            'status' => ParticipantStatus::Pending->value,
        ]);

        $component = Livewire\Livewire::actingAs($user)
            ->test(GamesPage::class)
            ->call('declineInvitation', $participant->id);

        assertDatabaseHas('game_participants', [
            'id' => $participant->id,
            'role' => ParticipantRole::Invited->value,
            'status' => ParticipantStatus::Rejected->value,
        ]);

        // Flash success is session-based — DB state confirms the decline.
    });

    it('rejects declining another users invitation', function () {
        $user = gamesPageCreateUser();
        $other = gamesPageCreateUser();
        $owner = gamesPageCreateUser();
        $game = gamesPageCreateGame(['owner_id' => $owner->id]);

        $participant = GameParticipant::create([
            'game_id' => $game->id,
            'user_id' => $other->id,
            'role' => ParticipantRole::Invited->value,
            'status' => ParticipantStatus::Pending->value,
        ]);

        Livewire\Livewire::actingAs($user)
            ->test(GamesPage::class)
            ->call('declineInvitation', $participant->id);

        assertDatabaseHas('game_participants', [
            'id' => $participant->id,
            'role' => ParticipantRole::Invited->value,
            'status' => ParticipantStatus::Pending->value,
        ]);
    });

});

// ═══════════════════════════════════════════════════════════
// COMMUNITY SECTION — DISPLAY & FILTERS
// ═══════════════════════════════════════════════════════════

// ═══════════════════════════════════════════════════════════
// COMMUNITY SECTION — ACTIVITY FEED
// ═══════════════════════════════════════════════════════════

describe('GamesPage — Community Activity Feed', function () {
    it('shows activity when a followed user creates a game', function () {
        $user = gamesPageCreateUser();
        $friend = gamesPageCreateUser();
        // User follows friend
        UserRelationship::follow($user, $friend);
        $game = gamesPageCreateGame(['owner_id' => $friend->id, 'name' => ['en' => 'Friend Created Game']]);

        actingAs($user)
            ->get('/en/dashboard/games')
            ->assertSee('Friend Created Game')
            ->assertSee(__('games.activity_created_game'));
    });

    it('shows activity when a followed user joins a game', function () {
        $user = gamesPageCreateUser();
        $friend = gamesPageCreateUser();
        $owner = gamesPageCreateUser();
        UserRelationship::follow($user, $friend);
        $game = gamesPageCreateGame(['owner_id' => $owner->id, 'name' => ['en' => 'Game Friend Joined']]);
        GameParticipant::create([
            'game_id' => $game->id,
            'user_id' => $friend->id,
            'role' => ParticipantRole::Player->value,
            'status' => ParticipantStatus::Approved->value,
        ]);

        actingAs($user)
            ->get('/en/dashboard/games')
            ->assertSee('Game Friend Joined')
            ->assertSee(__('games.activity_joined_game'));
    });

    it('shows activity when a followed user completes a game', function () {
        $user = gamesPageCreateUser();
        $friend = gamesPageCreateUser();
        UserRelationship::follow($user, $friend);
        $game = gamesPageCreateGame(['owner_id' => $friend->id, 'name' => ['en' => 'Completed Game'], 'status' => 'completed']);

        actingAs($user)
            ->get('/en/dashboard/games')
            ->assertSee('Completed Game')
            ->assertSee(__('games.activity_completed_game'));
    });

    it('does not show activity from unfollowed users', function () {
        $user = gamesPageCreateUser();
        $stranger = gamesPageCreateUser();
        $game = gamesPageCreateGame(['owner_id' => $stranger->id, 'name' => ['en' => 'Stranger Game']]);

        actingAs($user)
            ->get('/en/dashboard/games')
            ->assertDontSee('Stranger Game');
    });

    it('does not show games the viewer already owns or participates in', function () {
        $user = gamesPageCreateUser();
        $friend = gamesPageCreateUser();
        UserRelationship::follow($user, $friend);
        // Viewer owns this game — should not appear as "friend joined"
        $game = gamesPageCreateGame(['owner_id' => $user->id, 'name' => ['en' => 'My Own Game For Feed']]);
        GameParticipant::create([
            'game_id' => $game->id,
            'user_id' => $friend->id,
            'role' => ParticipantRole::Player->value,
            'status' => ParticipantStatus::Approved->value,
        ]);

        // Inspect the activity feed directly (instead of grepping the rendered
        // HTML for a heading). GameActivityFeedService::getPlayersJoined()
        // excludes viewer-owned/participated games via $gameIds->diff($viewerGameIds)
        // — the feed must contain NO item referencing this game.
        $feed = Livewire\Livewire::actingAs($user)
            ->test(GamesPage::class)
            ->viewData('activityFeed');

        $ownGameInFeed = $feed->first(fn ($item) => $item->entityId === (string) $game->id);
        expect($ownGameInFeed)->toBeNull("Viewer-owned game {$game->id} must not appear in the community activity feed.");
    });

    it('paginates activity feed at 15 per page', function () {
        $user = gamesPageCreateUser();
        $friend = gamesPageCreateUser();
        UserRelationship::follow($user, $friend);

        // Create 18 games owned by friend
        for ($i = 0; $i < 18; $i++) {
            gamesPageCreateGame(['owner_id' => $friend->id, 'name' => "Feed Game {$i}"]);
        }

        $component = Livewire\Livewire::actingAs($user)
            ->test(GamesPage::class);
        $feed = $component->viewData('activityFeed');

        expect($feed->count())->toBe(15);
        expect($feed->hasMorePages())->toBeTrue();
    });
});
