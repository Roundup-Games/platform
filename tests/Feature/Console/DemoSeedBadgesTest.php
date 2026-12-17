<?php

use App\Models\User;
use Database\Seeders\MembershipTypeSeeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| DemoSeedCommand — the two badges the demo could not reach
|--------------------------------------------------------------------------
|
| Campaign Compleat reads a completed campaign with six completed games of
| which 80% carry a recap; Chartered reads a countersigned charter. Neither
| could appear in a demo before 2026-12-07. The test has a file of its own
| because it is the only story that runs the badge sweep, and so the only
| one that holds the badge-definition lock while a long sweep runs: about
| two minutes at this scale, with every test that writes a badge definition
| waiting. It therefore runs with the nightly group, as the other sweep
| proofs do, and not in the parallel phase.
|
| Locks in the order tests/Pest.php defines them: badges (the sweep writes
| the badge definitions), then cities (the seed writes three hubs with
| fixed slugs and OSM ids, and their cells).
*/

beforeEach(function () {
    serializeBadgeDefinitionWrites();
    serializeCityRegistryWrites();

    seedDemoGameSystems();

    // The membership plans the game masters' memberships are built from.
    $this->seed(MembershipTypeSeeder::class);

    // Enough organizers for a completed campaign to be long enough.
    $this->artisan('demo:seed', [
        '--users' => '200',
        '--gms' => '60',
        '--subscribers' => '6',
    ])->assertSuccessful();
});

afterEach(function () {
    $this->artisan('demo:teardown', ['--force' => true])->assertSuccessful();
});

/** @return Illuminate\Database\Eloquent\Collection<string, User> */
function demoBadgeUsers()
{
    return User::where('email', 'like', '%@example.org')->get();
}

/** @return Collection<int, string> */
function demoBadgeCampaignIds()
{
    return DB::table('campaigns')->whereIn('owner_id', demoBadgeUsers()->pluck('id'))->pluck('id');
}

it('lets a demo campaign reach the two badges the demo could never produce', function () {
    // Campaign Compleat reads a completed campaign with six completed games
    // of which 80% carry a recap; Chartered reads a countersigned charter.
    $completedGames = DB::table('games')
        ->whereIn('campaign_id', demoBadgeCampaignIds())
        ->where('status', 'completed')
        ->selectRaw('campaign_id, count(*) as games');

    $long = DB::table('campaigns')
        ->joinSub($completedGames->groupBy('campaign_id'), 'completed', 'completed.campaign_id', '=', 'campaigns.id')
        ->where('campaigns.status', 'completed')
        ->where('completed.games', '>=', 6)
        ->count();

    // Exactly one: a campaign per fifty organizers, and sixty are seeded
    // here. The seeder used to draw it from every completed campaign and
    // skip an empty one, so about one seed in 400 extended nothing and this
    // count was zero.
    expect($long)->toBe(1);

    $this->artisan('badges:sync')->assertSuccessful();
    $this->artisan('badges:sweep')->assertSuccessful();

    $users = demoBadgeUsers()->pluck('id');
    $awarded = fn (string $key): bool => DB::table('badge_user')
        ->join('badge_definitions', 'badge_definitions.id', '=', 'badge_user.badge_definition_id')
        ->where('badge_definitions.key', $key)
        ->whereIn('badge_user.user_id', $users)
        ->exists();

    expect($awarded('campaign_compleat'))->toBeTrue()
        ->and($awarded('chartered'))->toBeTrue();
});
