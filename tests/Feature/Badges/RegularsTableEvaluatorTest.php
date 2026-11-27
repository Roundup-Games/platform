<?php

use App\Enums\AttendanceStatus;
use App\Enums\BadgeEventAction;
use App\Enums\BadgeSource;
use App\Models\BadgeEvent;
use App\Models\BadgeUser;
use App\Models\Game;
use App\Models\GameParticipant;
use App\Models\User;
use App\Services\Badges\BadgeService;
use App\Services\Badges\RegularsTableEvaluator;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * RegularsTableEvaluator (M069 S02 T3, spec §3 Participation row): the
 * recurring attendance streak — "consecutive months with ≥1 verified
 * attendance; 1 grace skip per 6 months", tiers 3/6/12.
 *
 * Every test pins the evaluator + sweep semantics directly; the nightly
 * command wiring (badges:sweep prepending badges:sync) is T4. Time is
 * frozen to mid-month 2026-06 so month buckets and the "open current
 * month" trailing-miss rule are deterministic. Only organizer-resolved
 * Attended rows count (never self check-in — spec anti-gaming note),
 * bucketed by session date (games.date_time), never resolution date.
 *
 * Lapse/requalify semantics ride BadgeService (T1 engine) — these tests
 * pin that the sweep routes through it: audited rows, in-place tier
 * changes, quiet lapses.
 */

/**
 * One resolved Attended session for the user in the given Y-m month,
 * returning the participant row (callers use the last one as evidence).
 */
// Badge-fixture serialization: see serializeBadgeDefinitionWrites() in tests/Pest.php.
beforeEach(fn () => serializeBadgeDefinitionWrites());

function regularsAttendMonth(User $user, string $month, AttendanceStatus $status = AttendanceStatus::Attended, bool $resolved = true): GameParticipant
{
    $game = Game::factory()->withoutGameSystems()->create([
        'date_time' => Carbon::parse("{$month}-15 18:00:00"),
        'attendance_resolved_at' => $resolved ? Carbon::parse("{$month}-20 12:00:00") : null,
    ]);

    return GameParticipant::factory()->create([
        'game_id' => $game,
        'user_id' => $user,
        'attendance_status' => $status,
    ]);
}

/**
 * One resolved Attended session per listed Y-m month, bulk-seeded
 * (M073/S02/T03): the whole month cohort (games + participants) seeds
 * as two INSERTs instead of ~35 factory queries per month-pair (six
 * Game observers + two GameParticipant observers — SEO/IndexNow/
 * landing-cache/city-cache/activity-log/dashboard side effects nothing
 * in this suite reads; the evaluators read only owner-free date_time/
 * attendance_resolved_at/attendance_status columns).
 *
 * Row parity is exact wherever the evaluator reads: games carry
 * byte-identical date_time + attendance_resolved_at, participants are
 * Approved+Attended with the observer's approved_at stamp mirrored
 * (game_participants has no updated_at) and explicit UUIDv7 ids +
 * created_at (HasPlatformUuid never fires on a raw insert). Returns
 * the made participant for the LAST month — callers use it as the
 * evidence row (the latest attended session by games.date_time).
 * Differentiated rows (unresolved sessions, non-attended statuses,
 * per-month evidence picks) stay on regularsAttendMonth() factories —
 * the tier-boundary DATASETS keep their exact month counts, only the
 * row write path changed.
 *
 * @param  array<int, string>  $months  ascending Y-m buckets
 */
function regularsAttendMonthsList(User $user, array $months): GameParticipant
{
    $now = now();
    $games = [];
    $participants = [];
    $latest = null;

    foreach ($months as $month) {
        $gameId = (string) Str::uuid7();
        $games[] = factoryInsertRow(Game::factory()->withoutGameSystems()->make([
            'date_time' => Carbon::parse("{$month}-15 18:00:00"),
            'attendance_resolved_at' => Carbon::parse("{$month}-20 12:00:00"),
        ]), [
            'id' => $gameId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $participantId = (string) Str::uuid7();
        $latest = GameParticipant::factory()->attended()->make([
            'game_id' => $gameId,
            'user_id' => $user->id,
        ]);
        // The made row carries its id so the caller's evidence
        // assertion can pin it — factoryInsertRow picks it back up
        // from getAttributes() for the INSERT.
        $latest->forceFill(['id' => $participantId]);
        $participants[] = factoryInsertRow($latest, [
            // game_participants runs $timestamps=false; the
            // GameParticipantObserver approved_at stamp and the
            // HasParticipantDefaults created_at stamp are mirrored.
            'approved_at' => $now,
            'created_at' => $now,
        ]);
    }

    DB::table('games')->insert($games);
    DB::table('game_participants')->insert($participants);

    return $latest;
}

/**
 * One resolved Attended session per month, ending at the current month
 * and reaching back $count months. Returns the final participant row.
 */
function regularsAttendMonths(User $user, int $count): GameParticipant
{
    $months = [];

    for ($monthsAgo = $count - 1; $monthsAgo >= 0; $monthsAgo--) {
        $months[] = now()->subMonths($monthsAgo)->format('Y-m');
    }

    return regularsAttendMonthsList($user, $months);
}

/**
 * The user's regulars_table hold row, or null when not held.
 */
function regularsTableHold(): ?BadgeUser
{
    return BadgeUser::query()
        ->whereHas('badgeDefinition', fn ($query) => $query->where('key', 'regulars_table'))
        ->first();
}

beforeEach(function () {
    $this->artisan('badges:sync')->assertSuccessful();
});

it('pins tier thresholds to consecutive attended months', function (int $months, string $tier) {
    $this->travelTo(Carbon::parse('2026-06-15 12:00:00'));

    $user = User::factory()->create();
    regularsAttendMonths($user, $months);

    $award = app(RegularsTableEvaluator::class)->evaluate($user);

    expect($award)->not->toBeNull()
        ->and($award->badgeKey)->toBe('regulars_table')
        ->and($award->tierKey)->toBe($tier);
})->with([
    '3 consecutive months → bronze' => [3, 'bronze'],
    '6 consecutive months → silver' => [6, 'silver'],
    '12 consecutive months → gold' => [12, 'gold'],
]);

it('proposes nothing below the bronze threshold', function () {
    $this->travelTo(Carbon::parse('2026-06-15 12:00:00'));

    $user = User::factory()->create();
    regularsAttendMonths($user, 2);

    expect(app(RegularsTableEvaluator::class)->evaluate($user))->toBeNull();
});

it('is a pure proposal — evaluate never writes badge state', function () {
    $this->travelTo(Carbon::parse('2026-06-15 12:00:00'));

    $user = User::factory()->create();
    regularsAttendMonths($user, 6);

    app(RegularsTableEvaluator::class)->evaluate($user);

    expect(BadgeUser::query()->count())->toBe(0)
        ->and(BadgeEvent::query()->count())->toBe(0);
});

it('forgives one skipped month per rolling six-month window', function () {
    $this->travelTo(Carbon::parse('2026-06-15 12:00:00'));

    $user = User::factory()->create();

    // March skipped: the window's only miss, so the run Jan..Jun spans
    // six calendar months with the forgiven gap included — silver.
    regularsAttendMonthsList($user, ['2026-01', '2026-02', '2026-04', '2026-05', '2026-06']);

    expect(app(RegularsTableEvaluator::class)->evaluate($user)?->tierKey)->toBe('silver');
});

it('does not forgive two walked misses exactly six months apart — the trailing window is inclusive', function () {
    // The grace rule's exact boundary, pinned deliberately (see the
    // evaluator docblock): February's miss sits in August's trailing
    // window (Feb..Jul), so August — exactly six months later — is NOT
    // forgiven, and the run dies at the August miss. Under the looser
    // reading (misses six months apart independent) August would be
    // forgiven and this dataset would earn silver.
    $this->travelTo(Carbon::parse('2026-08-15 12:00:00'));

    $user = User::factory()->create();

    // Covered: January and March..July. Misses: February and August
    // (the open month) — exactly six months apart.
    regularsAttendMonthsList($user, ['2026-01', '2026-03', '2026-04', '2026-05', '2026-06', '2026-07']);

    expect(app(RegularsTableEvaluator::class)->evaluate($user))->toBeNull();
});

it('forgives two walked misses seven months apart — the second has a clean half-year behind it', function () {
    // The mirror of the boundary above: February no longer sits in
    // September's trailing window (Mar..Aug), so the second miss is
    // forgiven and the run spans all nine walked calendar months —
    // silver.
    $this->travelTo(Carbon::parse('2026-09-15 12:00:00'));

    $user = User::factory()->create();

    // Covered: January and March..August. Misses: February and
    // September (the open month) — seven months apart.
    regularsAttendMonthsList($user, ['2026-01', '2026-03', '2026-04', '2026-05', '2026-06', '2026-07', '2026-08']);

    expect(app(RegularsTableEvaluator::class)->evaluate($user)?->tierKey)->toBe('silver');
});

it('breaks the run on a second miss inside one six-month window', function () {
    $this->travelTo(Carbon::parse('2026-06-15 12:00:00'));

    $user = User::factory()->create();

    // March burns the window's only grace, April ends the January run —
    // the fresh May..June start is two months, below every threshold.
    regularsAttendMonthsList($user, ['2026-01', '2026-02', '2026-05', '2026-06']);

    expect(app(RegularsTableEvaluator::class)->evaluate($user))->toBeNull();
});

it('keeps the run alive through a single trailing miss', function () {
    $this->travelTo(Carbon::parse('2026-06-15 12:00:00'));

    $user = User::factory()->create();

    // January..May covered (the helper would reach into June); June —
    // the open current month — is the window's only miss, so the run
    // still spans it: six calendar months, silver.
    regularsAttendMonthsList($user, ['2026-01', '2026-02', '2026-03', '2026-04', '2026-05']);

    expect(app(RegularsTableEvaluator::class)->evaluate($user)?->tierKey)->toBe('silver');
});

it('proposes nothing after two consecutive trailing misses', function () {
    $this->travelTo(Carbon::parse('2026-06-15 12:00:00'));

    $user = User::factory()->create();
    regularsAttendMonths($user, 4); // through April

    // No attendance since April: July burns the grace, August breaks
    // the run — a streak that no longer ends at the current month.
    $this->travel(2)->months();

    expect(app(RegularsTableEvaluator::class)->evaluate($user))->toBeNull();
});

it('never counts attendance the organizer has not resolved', function () {
    $this->travelTo(Carbon::parse('2026-06-15 12:00:00'));

    $user = User::factory()->create();

    // Resolved January..April, ending a month short of the helper's
    // usual current-month reach so May and June stay genuinely open.
    regularsAttendMonthsList($user, ['2026-01', '2026-02', '2026-03', '2026-04']);

    foreach (['2026-05', '2026-06'] as $month) {
        regularsAttendMonth($user, $month, AttendanceStatus::Attended, resolved: false);
    }

    // Self check-in shape (spec anti-gaming note): unresolved rows may
    // as well not exist — the trailing May/June gap breaks the run
    // exactly like any other double miss, and nothing is ever written.
    app(RegularsTableEvaluator::class)->sweep();

    expect(regularsTableHold())->toBeNull()
        ->and(BadgeEvent::query()->count())->toBe(0);
});

it('never counts non-attended participation statuses', function (string $february, string $march) {
    $this->travelTo(Carbon::parse('2026-06-15 12:00:00'));

    $user = User::factory()->create();

    regularsAttendMonth($user, '2026-01');
    regularsAttendMonth($user, '2026-02', AttendanceStatus::from($february));
    regularsAttendMonth($user, '2026-03', AttendanceStatus::from($march));
    regularsAttendMonth($user, '2026-04');
    regularsAttendMonth($user, '2026-05');
    regularsAttendMonth($user, '2026-06');

    // NoShow/LateCancel/Excused/CancelledEarly rows are not verified
    // attendance: February and March stay misses, February burns the
    // grace and March ends the January run — the fresh April..June
    // start is three months, bronze and never silver.
    expect(app(RegularsTableEvaluator::class)->evaluate($user)?->tierKey)->toBe('bronze');
})->with([
    'no-show then late cancel' => ['no_show', 'late_cancel'],
    'excused then cancelled early' => ['excused', 'cancelled_early'],
]);

it('counts a month once no matter how many sessions were attended', function () {
    $this->travelTo(Carbon::parse('2026-06-15 12:00:00'));

    $user = User::factory()->create();

    regularsAttendMonth($user, '2026-04');
    regularsAttendMonth($user, '2026-04');
    regularsAttendMonth($user, '2026-05');
    regularsAttendMonth($user, '2026-06');
    regularsAttendMonth($user, '2026-06');

    // Five sessions across three distinct months: one covered-month
    // bucket each, streak 3 — bronze, never inflated by session count.
    expect(app(RegularsTableEvaluator::class)->evaluate($user)?->tierKey)->toBe('bronze');
});

it('points the award at the most recent attended session as evidence', function () {
    $this->travelTo(Carbon::parse('2026-06-15 12:00:00'));

    $user = User::factory()->create();

    regularsAttendMonth($user, '2026-04');
    regularsAttendMonth($user, '2026-05');
    $latest = regularsAttendMonth($user, '2026-06');

    $award = app(RegularsTableEvaluator::class)->evaluate($user);

    // Evidence via the D170 morph alias, never the FQCN.
    expect($award?->evidenceType)->toBe('game_participant')
        ->and($award?->evidenceId)->toBe((string) $latest->id);
});

it('backfills the badge from months of fixtures with no prior state', function () {
    $this->travelTo(Carbon::parse('2026-06-15 12:00:00'));

    $user = User::factory()->create();
    $latest = regularsAttendMonths($user, 12);

    app(RegularsTableEvaluator::class)->sweep();

    $hold = regularsTableHold();
    $audit = BadgeEvent::query()->first();

    // The slice demo's second half: a year of attendance history, zero
    // badge state, one sweep → gold in place with a full audit row.
    expect($hold)->not->toBeNull()
        ->and($hold->tier)->toBe('gold')
        ->and($hold->evidence_type)->toBe('game_participant')
        ->and($hold->evidence_id)->toBe((string) $latest->id)
        ->and($audit?->action)->toBe(BadgeEventAction::Awarded)
        ->and(BadgeUser::query()->count())->toBe(1)
        ->and(BadgeEvent::query()->count())->toBe(1);
});

it('upgrades the tier in place as the streak grows', function () {
    $this->travelTo(Carbon::parse('2026-06-15 12:00:00'));

    $user = User::factory()->create();
    regularsAttendMonths($user, 3);

    $evaluator = app(RegularsTableEvaluator::class);
    $evaluator->sweep();

    expect(regularsTableHold()?->tier)->toBe('bronze');

    $this->travel(3)->months();

    regularsAttendMonthsList($user, ['2026-07', '2026-08', '2026-09']);

    $evaluator->sweep();

    // January..September is one unbroken nine-month run: silver lands
    // on the same row — one hold, one Awarded plus one Upgraded audit.
    expect(regularsTableHold()?->tier)->toBe('silver')
        ->and(BadgeUser::query()->count())->toBe(1)
        ->and(BadgeEvent::query()->where('action', BadgeEventAction::Upgraded)->count())->toBe(1);
});

it('quietly lapses a held badge when the streak breaks', function () {
    $this->travelTo(Carbon::parse('2026-06-15 12:00:00'));

    $user = User::factory()->create();
    regularsAttendMonths($user, 6);

    $evaluator = app(RegularsTableEvaluator::class);
    $evaluator->sweep();

    expect(regularsTableHold()?->tier)->toBe('silver');

    $this->travel(2)->months(); // nothing since June: the run is dead

    $evaluator->sweep();

    $hold = regularsTableHold();
    $audit = BadgeEvent::query()->where('action', BadgeEventAction::Lapsed)->first();

    // Spec §4: a broken streak greys out quietly — lapsed_at stamped,
    // row kept, one audit row carrying the machine-facing cause.
    expect($hold->lapsed_at)->not->toBeNull()
        ->and($hold->revoked_at)->toBeNull()
        ->and($audit)->not->toBeNull()
        ->and($audit->reason)->toBe('streak_broken');

    // Idempotent: a second sweep must not re-lapse or re-audit.
    $evaluator->sweep();

    expect(BadgeEvent::query()->where('action', BadgeEventAction::Lapsed)->count())->toBe(1);
});

it('requalifies a lapsed holder who returns to the table', function () {
    $this->travelTo(Carbon::parse('2026-06-15 12:00:00'));

    $user = User::factory()->create();
    regularsAttendMonths($user, 6);

    $evaluator = app(RegularsTableEvaluator::class);
    $evaluator->sweep(); // silver

    $this->travel(2)->months();
    $evaluator->sweep(); // lapsed

    expect(regularsTableHold()->lapsed_at)->not->toBeNull();

    // Distinct created_at per phase: badge_events timestamps are
    // second-precision, so ties would make the sequence below ambiguous.
    $this->travel(1)->seconds();
    regularsAttendMonthsList($user, ['2026-07', '2026-08']);

    $evaluator->sweep();

    $hold = regularsTableHold();
    $actions = BadgeEvent::query()->orderBy('created_at')->pluck('action')->all();

    // July and August close the gap: January..August is one unbroken
    // run again — requalified in place at the tier it earns.
    expect($hold->lapsed_at)->toBeNull()
        ->and($hold->revoked_at)->toBeNull()
        ->and($hold->tier)->toBe('silver')
        ->and($actions)->toBe([
            BadgeEventAction::Awarded,
            BadgeEventAction::Lapsed,
            BadgeEventAction::Requalified,
        ]);
});

it('sweeps current holders even when their participation history is gone', function () {
    $this->travelTo(Carbon::parse('2026-06-15 12:00:00'));

    $user = User::factory()->create();

    // An AUTOMATIC hold (sweep provenance): the sweep governs its own
    // awards — the streak is dead on arrival and the hold lapses.
    app(BadgeService::class)->award($user, 'regulars_table', 'bronze');

    // No Attended rows at all: the cohort's holder arm is what pulls
    // this user in.
    app(RegularsTableEvaluator::class)->sweep();

    expect(regularsTableHold()?->lapsed_at)->not->toBeNull()
        ->and(BadgeEvent::query()->where('action', BadgeEventAction::Lapsed)->count())->toBe(1);
});

it('never lapses a manual grant — an admin decision outlives the live signal', function () {
    $this->travelTo(Carbon::parse('2026-06-15 12:00:00'));

    $user = User::factory()->create();
    $admin = User::factory()->create();

    app(BadgeService::class)->award(
        $user,
        'regulars_table',
        'bronze',
        null,
        BadgeSource::Manual,
        $admin,
        'Offline club table, attendance not tracked on the platform',
    );

    // No Attended rows: the sweep pulls the holder in, sees a null
    // proposal, and must NOT undo the admin's explicit grant — lapse()
    // exempts manual-source holds (revocation stays the admin's move).
    app(RegularsTableEvaluator::class)->sweep();

    $hold = regularsTableHold();
    expect($hold?->lapsed_at)->toBeNull()
        ->and($hold?->source)->toBe(BadgeSource::Manual)
        ->and(BadgeEvent::query()->where('action', BadgeEventAction::Lapsed)->count())->toBe(0);
});
