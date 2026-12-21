<?php

namespace App\Services;

use App\Enums\AttendanceResolutionMethod;
use App\Enums\AttendanceStatus;
use App\Enums\GameStatus;
use App\Enums\NotificationCategory;
use App\Enums\ParticipantStatus;
use App\Jobs\ResolveAttendance;
use App\Models\AttendanceReport;
use App\Models\Game;
use App\Models\GameParticipant;
use App\Models\User;
use App\Notifications\AttendanceReported;
use App\Notifications\DisputeResolved;
use Escalated\Laravel\Enums\TicketChannel;
use Escalated\Laravel\Enums\TicketPriority;
use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Models\Department;
use Escalated\Laravel\Models\Tag;
use Escalated\Laravel\Models\Ticket;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

class AttendanceService
{
    // ── Tunable thresholds (read from config/attendance.php) ────

    public static function quarantineThreshold(): int
    {
        $v = config('attendance.quarantine_threshold', 3);

        // 0 (or any non-positive value) disables the volume quarantine entirely.
        return is_int($v) ? max($v, 0) : 3;
    }

    public static function quarantineLookbackDays(): int
    {
        $v = config('attendance.quarantine_lookback_days', 30);

        return is_int($v) ? $v : 30;
    }

    public static function lowReliabilityThreshold(): float
    {
        $v = config('attendance.low_reliability_threshold', 50.0);

        return is_numeric($v) ? (float) $v : 50.0;
    }

    public static function lowReliabilityMultiplier(): float
    {
        $v = config('attendance.low_reliability_multiplier', 0.5);

        return is_numeric($v) ? (float) $v : 0.5;
    }

    public static function hostCancelMinRoster(): int
    {
        $v = config('attendance.host_cancel_min_roster', 1);

        return is_int($v) ? $v : 1;
    }

    public static function hostCancelLateHours(): int
    {
        $v = config('attendance.host_cancel_late_hours', 24);

        return is_int($v) ? $v : 24;
    }

    public function __construct(
        private readonly ReliabilityScoreService $reliabilityService,
        private readonly OneShotEpilogueService $epilogueService,
    ) {}

    // ── 1. Report submission (consensus system) ─────────────────

    /**
     * Submit attendance reports for multiple participants in a single call.
     *
     * Each entry in $reports is ['reported_id' => uuid, 'status' => string, 'reason' => ?string].
     * Validates: reporter is participant, game is completed, window is open,
     * no self-reporting, host-excused requires reason, non-hosts can only use attended/no_show.
     * Creates one AttendanceReport per entry with grief resistance applied.
     * If all participants have filed after this batch, triggers early resolution.
     *
     * @param  array<array{reported_id: string, status: string, reason?: string}>  $reports
     * @return array{success: bool, reason: string, created?: int} The
     *                                                             created key is present on success (M079 review: the
     *                                                             true insert count — the race filter can drop entries
     *                                                             between validation and the insert).
     */
    public function submitReport(Game $game, User $reporter, array $reports): array
    {
        // Rate limit the write path (per-user) as defense-in-depth against
        // client-side spam, independent of grief resistance. Limits DB inserts
        // + notification dispatch. Matches ParticipantService's limiter shape.
        $rateLimitKey = 'attendance-submit:'.$reporter->id;
        if (RateLimiter::tooManyAttempts($rateLimitKey, 10)) {
            return ['success' => false, 'reason' => __('games.error_attendance_rate_limited')];
        }
        RateLimiter::hit($rateLimitKey, 60);

        // Game must be completed
        if ($game->status !== GameStatus::Completed) {
            return ['success' => false, 'reason' => 'Cannot report attendance for a game that is not completed'];
        }

        // Attendance window must be open
        if ($game->attendance_window_opens_at !== null && now()->lt($game->attendance_window_opens_at)) {
            return ['success' => false, 'reason' => 'Attendance reporting window has not opened yet'];
        }

        if ($game->attendance_window_closes_at !== null && now()->gt($game->attendance_window_closes_at)) {
            return ['success' => false, 'reason' => 'Attendance reporting window has closed'];
        }

        // Reporter must be an approved participant
        /** @var GameParticipant|null $reporterParticipant */
        $reporterParticipant = $game->participants()
            ->whereBelongsTo($reporter)
            ->where('status', ParticipantStatus::Approved->value)
            ->first();

        if ($reporterParticipant === null) {
            return ['success' => false, 'reason' => 'Reporter is not an approved participant in this game'];
        }

        // Determine if reporter is the host
        $isHost = $game->owner_id === $reporter->id;

        // Apply grief resistance once for the reporter
        $griefCheck = $this->checkGriefResistance($reporter, $game);

        if (! $griefCheck['allowed']) {
            Log::warning('Attendance report batch blocked by grief resistance', [
                'game_id' => $game->id,
                'reporter_id' => $reporter->id,
                'reason' => $griefCheck['reason'] ?? 'quarantined',
            ]);

            return ['success' => false, 'reason' => 'Report blocked: '.($griefCheck['reason'] ?? 'reporter is quarantined')];
        }

        $weight = $griefCheck['weight_multiplier'];

        // Pre-fetch approved participant IDs to avoid N+1 in validation loop
        $approvedUserIds = $game->participants()
            ->where('status', ParticipantStatus::Approved->value)
            ->pluck('user_id')
            ->flip();

        // Check for duplicate reports (same reporter + reported user in this game)
        $alreadyReportedIds = AttendanceReport::whereBelongsTo($game)
            ->whereBelongsTo($reporter, 'reporter')
            ->pluck('reported_id')
            ->flip();

        // Validate each report entry
        $validStatuses = [AttendanceStatus::Attended->value, AttendanceStatus::NoShow->value, AttendanceStatus::Excused->value];

        // In-batch duplicate guard: the DB-prefetched set above only knows
        // about rows that already exist, so an in-batch duplicate (the same
        // reported user twice in one submission) would otherwise slip past
        // both the loop check and the race filter and insert two rows —
        // double-counting this reporter's votes at resolution time. The web
        // form surface is structurally immune (its array is keyed by
        // participant id); batch callers (the MCP attendance tool) are not,
        // so the guard lives here where every caller is protected.
        $seenInBatch = [];

        foreach ($reports as $entry) {
            $reportedId = $entry['reported_id'];
            $status = $entry['status'];

            if ($reportedId === '' || $status === '') {
                return ['success' => false, 'reason' => 'Each report must include reported_id and status'];
            }

            if (! in_array($status, $validStatuses, true)) {
                return ['success' => false, 'reason' => "Invalid attendance status: {$status}. Allowed: attended, no_show, excused"];
            }

            // No self-reporting
            if ($reportedId === $reporter->id) {
                return ['success' => false, 'reason' => 'Cannot report your own attendance'];
            }

            // Non-host reporters can only use attended or no_show
            if (! $isHost && ! in_array($status, [AttendanceStatus::Attended->value, AttendanceStatus::NoShow->value], true)) {
                return ['success' => false, 'reason' => 'Non-host reporters can only report attended or no_show'];
            }

            // Host excused requires a reason
            if ($status === AttendanceStatus::Excused->value && ($entry['reason'] ?? '') === '') {
                return ['success' => false, 'reason' => 'Excused reports must include a reason'];
            }

            // Reported user must be an approved participant
            if (! isset($approvedUserIds[$reportedId])) {
                return ['success' => false, 'reason' => "Reported user {$reportedId} is not an approved participant"];
            }

            // Cannot report the same person twice in the same game
            if (isset($alreadyReportedIds[$reportedId])) {
                return ['success' => false, 'reason' => 'You have already reported attendance for this participant'];
            }

            // ... nor twice within this batch
            if (isset($seenInBatch[$reportedId])) {
                return ['success' => false, 'reason' => 'Duplicate report entries for the same participant in one submission'];
            }

            $seenInBatch[$reportedId] = true;
        }

        // Race guard: filter out already-reported users (handles double-submit between
        // the validation loop above and the DB insert below). This IS reachable when a
        // concurrent request inserts a report after the validation fast-fail check but
        // before we reach this filter.
        $reports = array_values(array_filter($reports, fn ($entry) => ! isset($alreadyReportedIds[$entry['reported_id']])));

        if ($reports === []) {
            return ['success' => false, 'reason' => 'No new reports to submit (all already reported)'];
        }

        // Create reports in a transaction
        $created = 0;
        DB::transaction(function () use ($game, $reporter, $reports, $weight, $griefCheck, &$created) {
            foreach ($reports as $entry) {
                $game->attendanceReports()->create([
                    'reporter_id' => $reporter->id,
                    'reported_id' => $entry['reported_id'],
                    'status' => $entry['status'],
                    'weight_applied' => $weight,
                    'is_corroborated' => false,
                    'quarantined' => $griefCheck['quarantined'],
                    'reason' => $entry['reason'] ?? null,
                ]);

                $created++;
            }

            // Re-evaluate corroboration now that this batch is recorded. If this
            // reporter is the second independent voice to agree on a status for
            // someone, all agreeing reports flip to is_corroborated=true — which
            // keeps them out of the grief-resistance uncorroborated-game count.
            app(AttendanceResolutionService::class)->markCorroborated($game);
        });

        Log::info('Attendance reports submitted', [
            'game_id' => $game->id,
            'reporter_id' => $reporter->id,
            'report_count' => $created,
            'weight' => $weight,
            'quarantined' => $griefCheck['quarantined'],
        ]);

        // Send notification to each reported user (batch-fetch users and reports)
        try {
            $notificationService = app(NotificationService::class);
            $reportedIds = collect($reports)->pluck('reported_id')->unique();
            $usersById = User::whereIn('id', $reportedIds)->get()->keyBy('id');
            $freshReports = AttendanceReport::whereBelongsTo($game)
                ->whereBelongsTo($reporter, 'reporter')
                ->whereIn('reported_id', $reportedIds)
                ->get()
                ->groupBy('reported_id');

            foreach ($reports as $entry) {
                $reportedUser = $usersById[$entry['reported_id']] ?? null;
                if ($reportedUser !== null) {
                    $report = ($freshReports[$entry['reported_id']] ?? collect())->last();

                    if ($report) {
                        $notificationService->send(
                            $reportedUser,
                            new AttendanceReported($game, $report),
                            NotificationCategory::AttendanceReported,
                        );
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Failed to send some attendance reported notifications', [
                'game_id' => $game->id,
                'reporter_id' => $reporter->id,
                'error' => $e->getMessage(),
            ]);
        }

        // Check if all approved participants have filed reports → trigger early resolution
        $this->checkAndResolveEarlyConsensus($game);

        return ['success' => true, 'reason' => "{$created} report(s) submitted", 'created' => $created];
    }

    /**
     * Check if all approved participants have filed at least one report.
     * If so, trigger early consensus resolution.
     */
    private function checkAndResolveEarlyConsensus(Game $game): void
    {
        $approvedParticipantCount = $game->participants()
            ->where('status', ParticipantStatus::Approved->value)
            ->count();

        $distinctReporters = AttendanceReport::whereBelongsTo($game)
            ->distinct()
            ->count('reporter_id');

        if ($distinctReporters >= $approvedParticipantCount) {
            Log::info('All participants have filed reports — dispatching early consensus resolution', [
                'game_id' => $game->id,
                'participants' => $approvedParticipantCount,
                'reporters' => $distinctReporters,
            ]);

            // Dispatch to queue instead of running synchronously — resolution involves
            // per-participant reliability recomputation and notification dispatch which
            // can take seconds for large games. The idempotent guard in resolveGameAttendance
            // prevents double-resolution if the timeout job also fires.
            ResolveAttendance::dispatch($game, AttendanceResolutionMethod::EarlyConsensus);
        }
    }

    // ── 2. Consensus resolution ─────────────────────────────────

    // ── 3. Grief resistance (kept from prior implementation) ────

    /**
     * Check grief resistance for a reporter on a specific game.
     *
     * Evaluates reporter reliability, report volume, and timeliness.
     *
     * @return array{allowed: bool, weight_multiplier: float, quarantined: bool, reason?: string}
     */
    public function checkGriefResistance(User $reporter, Game $game): array
    {
        $weightMultiplier = 1.0;
        $quarantined = false;

        // 1. Check reporter's own reliability score
        /** @var array{score?: float, game_count?: int, tier?: string, weights_applied?: array<string, mixed>}|null $reliabilityData */
        $reliabilityData = $reporter->reliability_score;
        $reporterScore = is_array($reliabilityData) && isset($reliabilityData['score'])
            ? $reliabilityData['score']
            : 100.0;

        if ($reporterScore < self::lowReliabilityThreshold()) {
            $weightMultiplier *= self::lowReliabilityMultiplier();

            Log::info('Reduced report weight due to low reporter reliability', [
                'reporter_id' => $reporter->id,
                'reporter_score' => $reporterScore,
                'multiplier' => $weightMultiplier,
            ]);
        }

        // 2. Check volume: distinct game sessions with uncorroborated reports in last 30 days.
        //    Only counts games that resolved by EarlyConsensus (every approved
        //    participant reported). Absence of corroboration in a Timeout/Manual
        //    game just means low engagement — not a grief signal — so those are
        //    excluded. See config/attendance.php for the rationale and prod split.
        $threshold = self::quarantineThreshold();

        if ($threshold > 0) {
            $uncorroboratedGameCount = AttendanceReport::whereBelongsTo($reporter, 'reporter')
                ->where('attendance_reports.is_corroborated', false)
                ->where('attendance_reports.created_at', '>=', now()->subDays(self::quarantineLookbackDays()))
                ->join('games', 'games.id', '=', 'attendance_reports.game_id')
                ->whereNotNull('games.attendance_resolved_at')
                ->where('games.attendance_resolution_method', AttendanceResolutionMethod::EarlyConsensus->value)
                ->distinct()
                ->count('attendance_reports.game_id');

            if ($uncorroboratedGameCount >= $threshold) {
                $quarantined = true;

                Log::warning('Reporter quarantined for excessive uncorroborated reports', [
                    'reporter_id' => $reporter->id,
                    'uncorroborated_game_count' => $uncorroboratedGameCount,
                    'threshold' => $threshold,
                ]);

                return [
                    'allowed' => false,
                    'weight_multiplier' => 0.0,
                    'quarantined' => true,
                    'reason' => 'Quarantined: '.$uncorroboratedGameCount.' uncorroborated early-consensus game sessions in '.self::quarantineLookbackDays().' days',
                ];
            }
        }

        // Timeliness weighting was removed under the consensus redesign: per
        // config/attendance.php, all reports within the reporting window carry
        // full weight regardless of when they are filed. The reporting window
        // gate (submitReport) already refuses reports filed past the window, so
        // weight reduction for late reports is obsolete.

        return [
            'allowed' => true,
            'weight_multiplier' => round($weightMultiplier, 2),
            'quarantined' => false,
        ];
    }

    /**
     * Sets the attendance status, reporter, timestamp, and weight.
     * Triggers reliability recomputation for the reported user.
     */
    public function recordAttendance(GameParticipant $participant, string $status, ?User $reporter = null, ?float $weightOverride = null): void
    {
        $participant->forceFill([
            'attendance_status' => $status,
            'attendance_reported_by' => $reporter?->id,
            'attendance_reported_at' => now(),
            'attendance_weight' => $weightOverride ?? 1.0,
        ])->save();

        Log::info('Attendance recorded on participant', [
            'participant_id' => $participant->id,
            'user_id' => $participant->user_id,
            'game_id' => $participant->game_id,
            'status' => $status,
            'weight' => $weightOverride ?? 1.0,
            'reporter_id' => $reporter?->id,
        ]);

        // Trigger reliability recomputation
        $this->reliabilityService->recomputeAfterAttendance($participant);

        // Forward the resolved outcome to reliability analytics.
        $statusEnum = AttendanceStatus::tryFrom($status);
        if ($statusEnum !== null) {
            app(PostHogAnalytics::class)->captureAttendanceOutcome($participant, $statusEnum, 'report');
        }
    }

    /**
     * Record a host cancellation offence if cancelled <24h before game time.
     *
     * Only records if the roster was above min_players at the time of cancellation.
     */
    public function recordHostCancellationOffence(Game $game): void
    {
        // Only applies to cancelled games
        if ($game->status !== GameStatus::Canceled) {
            return;
        }

        // Check timing: was it cancelled within 24h of game time?
        $hoursUntilGame = now()->diffInHours($game->date_time, false);
        if ($hoursUntilGame >= self::hostCancelLateHours()) {
            return;
        }

        // Check peak roster
        $peakRoster = $game->participants()
            ->where('user_id', '!=', $game->owner_id)
            ->whereIn('status', [
                ParticipantStatus::Approved->value,
                ParticipantStatus::Removed->value,
            ])
            ->count();

        if ($peakRoster < self::hostCancelMinRoster()) {
            return;
        }

        // Find the host's participant record
        $hostParticipant = $game->participants()
            ->where('user_id', $game->owner_id)
            ->first();

        // Record the late cancel atomically: report + reliability
        DB::transaction(function () use ($hostParticipant, $game) {
            $game->attendanceReports()->create([
                'reporter_id' => $game->owner_id,
                'reported_id' => $game->owner_id,
                'status' => AttendanceStatus::LateCancel->value,
                'weight_applied' => ReliabilityScoreService::HOST_WEIGHTS['host_cancel_late'],
                'is_corroborated' => true,
                'quarantined' => false,
            ]);

            if ($hostParticipant !== null) {
                $hostParticipant->forceFill([
                    'attendance_status' => AttendanceStatus::LateCancel->value,
                    'attendance_reported_at' => now(),
                    'attendance_weight' => ReliabilityScoreService::HOST_WEIGHTS['host_cancel_late'],
                ])->save();

                $this->reliabilityService->recomputeAfterAttendance($hostParticipant);
            } else {
                Log::warning('Host cancellation offence: no participant record for owner (data integrity issue), reliability score unchanged', [
                    'game_id' => $game->id,
                    'host_id' => $game->owner_id,
                ]);

                $host = User::find($game->owner_id);
                if ($host !== null) {
                    $result = $this->reliabilityService->computeScore($host);
                    $host->forceFill([
                        'reliability_score' => [
                            'score' => $result['score'],
                            'game_count' => $result['game_count'],
                            'tier' => $result['tier'],
                            'weights_applied' => $result['weights_applied'],
                        ],
                        'reliability_computed_at' => now(),
                    ])->save();
                }
            }
        });

        Log::info('Host cancellation offence recorded', [
            'game_id' => $game->id,
            'host_id' => $game->owner_id,
            'hours_until_game' => $hoursUntilGame,
            'peak_roster' => $peakRoster,
        ]);

        // Forward the host late-cancel outcome to reliability analytics. Only
        // when a participant record exists — the else-branch above has no
        // participant, in which case the reliability score alone was recomputed.
        if ($hostParticipant !== null) {
            app(PostHogAnalytics::class)->captureAttendanceOutcome(
                $hostParticipant,
                AttendanceStatus::LateCancel,
                'host_cancel',
            );
        }
    }

    /**
     * Resolve a declared linked recreate (D318/D319): turn the host's
     * late-cancel offence on the cancelled predecessor into a neutral
     * cancelled_early once the replacement is actually published.
     *
     * recordHostCancellationOffence() records the offence exactly as it always
     * did when the game is cancelled. Neutrality is granted only here, on the
     * positive act of publishing the replacement: a declared recreate that is
     * never published leaves the offence standing, and a recreate is never
     * inferred from an unrelated later clone.
     *
     * BOTH rows are flipped because each alone is wrong — the participant row
     * alone leaves a LateCancel report a later recompute could resurrect, the
     * report alone leaves the participant's stored weight stale.
     *
     * Idempotent: a second call on an already-flipped offence changes nothing
     * and still returns true. A cancel that recorded no offence (more than 24h
     * out) also returns true — there is simply nothing to flip.
     *
     * @return bool True when the pair is a valid declared linked recreate, whether or not an offence existed; false when a precondition fails, in which case nothing is changed.
     */
    public function resolveLinkedRecreate(Game $old, Game $new): bool
    {
        if (! $this->isDeclaredLinkedRecreate($old, $new)) {
            return false;
        }

        $resolved = false;
        $offenceFlipped = false;

        DB::transaction(function () use ($old, $new, &$resolved, &$offenceFlipped): void {
            // Canonical lock order (entity row first, then participant rows), so
            // two replacements racing for the same predecessor serialise here
            // instead of both finding the offence still standing.
            /** @var Game|null $predecessor */
            $predecessor = Game::query()->whereKey($old->getKey())->lockForUpdate()->first();

            // Re-checked on the locked row — the caller's copy may be stale.
            if ($predecessor === null || ! $this->isDeclaredLinkedRecreate($predecessor, $new)) {
                return;
            }

            $resolved = true;

            /** @var GameParticipant|null $hostParticipant */
            $hostParticipant = $predecessor->participants()
                ->where('user_id', $predecessor->owner_id)
                ->lockForUpdate()
                ->first();

            $reportsFlipped = $predecessor->attendanceReports()
                ->where('reporter_id', $predecessor->owner_id)
                ->where('reported_id', $predecessor->owner_id)
                ->where('status', AttendanceStatus::LateCancel->value)
                ->update([
                    'status' => AttendanceStatus::CancelledEarly->value,
                    'weight_applied' => ReliabilityScoreService::WEIGHTS['cancelled_early'],
                ]);

            $participantFlipped = false;

            if ($hostParticipant !== null && $hostParticipant->attendance_status === AttendanceStatus::LateCancel) {
                // attendance_reported_at is deliberately left alone: it still
                // records WHEN the host cancelled.
                $hostParticipant->forceFill([
                    'attendance_status' => AttendanceStatus::CancelledEarly->value,
                    'attendance_weight' => ReliabilityScoreService::WEIGHTS['cancelled_early'],
                ])->save();

                $participantFlipped = true;
            }

            if (! $participantFlipped && $reportsFlipped === 0) {
                return;
            }

            $offenceFlipped = true;

            if ($hostParticipant !== null) {
                $this->reliabilityService->recomputeAfterAttendance($hostParticipant);
            }
        });

        if (! $resolved) {
            return false;
        }

        Log::info('recreate.resolved', [
            'old_game_id' => $old->id,
            'new_game_id' => $new->id,
            'host_id' => $old->owner_id,
            'offence_flipped' => $offenceFlipped,
        ]);

        // Forward the resolved recreate to product analytics. Ids only — no
        // participant data. A no-op without consent; never throws.
        $host = $new->owner;

        if ($host instanceof User) {
            app(PostHogAnalytics::class)->capture($host, 'game.recreated', [
                'old_game_id' => $old->id,
                'new_game_id' => $new->id,
            ]);
        }

        return true;
    }

    /**
     * Signal, never act: a linked replacement was cancelled.
     *
     * The recreate path waives the host's late-cancel offence once the
     * replacement is published (D318/D319). A host can then cancel that
     * replacement — it carries no roster until the former players are
     * re-invited and opt in, and the offence needs one (hostCancelMinRoster)
     * — and the original offence stays waived. That outcome is accepted for
     * now (D333); this line is what makes it reviewable.
     *
     * What it says, ids and flags only:
     *  - offence_waived: the predecessor's offence IS waived. Read off the
     *    predecessor's host row: only resolveLinkedRecreate() ever writes
     *    cancelled_early there (a host cannot leave their own game), and it
     *    keeps the report timestamp the offence recorded.
     *  - chain_continued: the host declared another recreate when cancelling
     *    this one, so the waiver still waits for a replacement.
     *  - actor_id: who cancelled — the host, an admin, or null on a system
     *    path such as anonymisation.
     *
     * The shape to review is offence_waived, not chain_continued, cancelled
     * by the host. A log line rather than an analytics event on purpose:
     * analytics is consent-gated and would undercount.
     */
    public function noteCancelledReplacement(Game $replacement): void
    {
        $predecessor = Game::query()->find($replacement->recreates_game_id);

        if ($predecessor === null) {
            return;
        }

        $hostRow = $predecessor->participants()
            ->where('user_id', $predecessor->owner_id)
            ->first(['attendance_status', 'attendance_reported_at']);

        Log::info('recreate.replacement_cancelled', [
            'game_id' => $replacement->id,
            'predecessor_id' => $predecessor->id,
            'host_id' => $predecessor->owner_id,
            'actor_id' => Auth::id(),
            'offence_waived' => $hostRow !== null
                && $hostRow->attendance_status === AttendanceStatus::CancelledEarly
                && $hostRow->attendance_reported_at !== null,
            'chain_continued' => $replacement->recreate_declared_at !== null,
        ]);
    }

    /**
     * Do these two games form a declared linked recreate? Every condition
     * must hold — a failure means the offence stands and nothing is changed.
     *
     *  - the new game carries the explicit link to the predecessor
     *  - the host declared "Recreate with changes" when cancelling
     *  - both games have the same owner (the offence belongs to that host)
     *  - the predecessor really is cancelled
     */
    private function isDeclaredLinkedRecreate(Game $old, Game $new): bool
    {
        return $new->recreates_game_id === $old->getKey()
            && $old->recreate_declared_at !== null
            && $old->owner_id === $new->owner_id
            && $old->status === GameStatus::Canceled;
    }

    // ── 5. Read-only query methods ─────────────────────────────

    /**
     * Compute vote tallies for all reported participants in a game.
     *
     * Single grouped query: SELECT reported_id, status, COUNT(*) FROM attendance_reports GROUP BY reported_id, status.
     *
     * @return array<string, array{attended: int, no_show: int, excused: int}>
     */
    public function getVoteTallies(Game $game): array
    {
        $rows = AttendanceReport::whereBelongsTo($game)
            ->selectRaw('reported_id, status, COUNT(*) as count')
            ->groupBy('reported_id', 'status')
            ->get();

        $tallies = [];

        foreach ($rows as $row) {
            /** @var string $reportedId */
            $reportedId = $row->reported_id;

            if (! isset($tallies[$reportedId])) {
                // Only consensus-reportable statuses; late_cancel is a pre-game host
                // action and should not appear in vote tallies.
                $tallies[$reportedId] = ['attended' => 0, 'no_show' => 0, 'excused' => 0];
            }

            $statusKey = $row->status->value;

            if (isset($tallies[$reportedId][$statusKey])) {
                $tallies[$reportedId][$statusKey] = (int) $row->count;
            }
        }

        return $tallies;
    }

    /**
     * Check if a user has filed any attendance report for a game.
     */
    public function hasUserReported(Game $game, User $user): bool
    {
        return AttendanceReport::whereBelongsTo($game)
            ->whereBelongsTo($user, 'reporter')
            ->exists();
    }

    /**
     * Get the viewer's own resolved attendance status from their participant record.
     *
     * Returns null if the participant has no resolved status yet.
     */
    public function getUserReportedStatus(Game $game, User $viewer): ?AttendanceStatus
    {
        /** @var GameParticipant|null $participant */
        $participant = $game->participants()
            ->whereBelongsTo($viewer)
            ->first();

        return $participant?->attendance_status;
    }

    /**
     * Handle game completion — called when game status transitions to completed.
     *
     * Sets the attendance reporting window on the game.
     */
    public function handleGameCompletion(Game $game): void
    {
        $windowOpens = now();
        $wh = config('attendance.reporting_window_hours', 72);
        $windowCloses = $windowOpens->copy()->addHours(is_numeric($wh) ? (int) $wh : 72);

        $game->forceFill([
            'attendance_window_opens_at' => $windowOpens,
            'attendance_window_closes_at' => $windowCloses,
        ])->save();

        Log::info('Game completion handled — attendance window set', [
            'game_id' => $game->id,
            'window_opens' => $windowOpens->toIso8601String(),
            'window_closes' => $windowCloses->toIso8601String(),
        ]);

        // One-shot Epilogue bulletin (M071 S03, D219): both completion paths
        // (host completeGame and AutoCompleteGames) converge here after the
        // status save — so the Game::updated bulletin expiry sweep has
        // already run and the pinned insert is safe. Campaign games no-op
        // inside the service (journal surface instead).
        //
        // Deferred to afterCommit and failure-isolated on purpose: both
        // callers run this inside the completion transaction, and a
        // bulletin fan-out throw (observer cache invalidation, Discord
        // dispatch under a sync queue) must NEVER roll back the status
        // save — the host would see a 500 and AutoCompleteGames would
        // retry the game every run. The epilogue is best-effort; the
        // idempotency guard inside createFor makes any later retry
        // converge on exactly one pinned bulletin.
        DB::afterCommit(function () use ($game): void {
            try {
                $this->epilogueService->createFor($game);
            } catch (\Throwable $e) {
                Log::warning('epilogue.creation_failed', [
                    'game_id' => $game->id,
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }

    // ── 6. Dispute flow ────────────────────────────────────────

    /**
     * Submit an attendance dispute for a NoShow participant.
     *
     * Authorization: caller must be the participant's user.
     * Validates: participant has a resolved attendance_status of NoShow,
     *            and has not already disputed (attendance_disputed_at is null).
     * Creates an Escalated ticket with full context, marks attendance_disputed_at.
     *
     * @return array{success: bool, reason: string}
     */
    public function disputeAttendanceStatus(GameParticipant $participant, string $reason, User $caller): array
    {
        // Authorization: caller must be the participant's user
        if ($participant->user_id !== $caller->id) {
            return ['success' => false, 'reason' => 'Only the affected participant can dispute their attendance'];
        }

        // Validate: must have a resolved attendance status of NoShow. Kept in a
        // local: the status is nullable on the row, and the disputed status the
        // ticket records is the one validated here.
        $disputedStatus = $participant->attendance_status;
        if ($disputedStatus !== AttendanceStatus::NoShow) {
            return ['success' => false, 'reason' => 'Only NoShow attendance can be disputed'];
        }

        // Validate: not already disputed
        if ($participant->attendance_disputed_at !== null) {
            return ['success' => false, 'reason' => 'This attendance has already been disputed'];
        }

        // Validate: reason is required
        if (trim($reason) === '') {
            return ['success' => false, 'reason' => 'A reason for the dispute is required'];
        }

        $game = $participant->game;

        if ($game === null) {
            return ['success' => false, 'reason' => 'Game not found'];
        }

        // Gather attendance report IDs for this participant
        $reportIds = AttendanceReport::whereBelongsTo($game)
            ->where('reported_id', $participant->user_id)
            ->pluck('id')
            ->toArray();

        // Find or skip the Events department
        $department = Department::where('name', 'Events')->first();

        if ($department === null) {
            Log::warning('attendance_dispute.missing_department', [
                'message' => 'Events department not found — dispute ticket will have no department',
                'participant_id' => $participant->id,
                'game_id' => $game->id,
            ]);
        }

        DB::transaction(function () use ($participant, $reason, $caller, $game, $reportIds, $department, $disputedStatus) {
            // Create Escalated ticket
            $ticket = $caller->escalatedTickets()->create([
                'subject' => 'Attendance Dispute: '.$game->name,
                'description' => $reason,
                'status' => TicketStatus::Open->value,
                'priority' => TicketPriority::Medium->value,
                'department_id' => $department?->id,
                'ticket_type' => 'attendance_dispute',
                'channel' => TicketChannel::Web->value,
                'metadata' => [
                    'game_id' => $game->id,
                    'participant_id' => $participant->id,
                    'user_id' => $participant->user_id,
                    'disputed_status' => $disputedStatus->value,
                    'reason' => $reason,
                    'attendance_report_ids' => $reportIds,
                ],
            ]);

            // Apply attendance-dispute tag
            $tag = Tag::where('name', 'attendance-dispute')->first();
            if ($tag !== null) {
                $ticket->tags()->syncWithoutDetaching($tag);
            }

            // Mark disputed_at on participant
            $participant->forceFill([
                'attendance_disputed_at' => now(),
            ])->save();

            Log::info('Attendance dispute ticket created', [
                'game_id' => $game->id,
                'participant_id' => $participant->id,
                'user_id' => $caller->id,
                'ticket_id' => $ticket->id,
                'ticket_reference' => $ticket->reference,
                'disputed_status' => $participant->attendance_status->value ?? '',
            ]);
        });

        return ['success' => true, 'reason' => 'Dispute submitted successfully'];
    }

    /**
     * Admin-resolve an attendance dispute by overriding a participant's status.
     *
     * Called from Filament (S05) or ticket resolution hook.
     * Sets the new attendance_status on the participant,
     * logs the override on an attendance report record,
     * and triggers reliability recalculation.
     *
     * @return array{success: bool, reason: string}
     */
    public function adminResolveAttendance(GameParticipant $participant, AttendanceStatus $newStatus, User $admin, string $overrideReason, bool $requireDispute = true): array
    {
        // Defense-in-depth: verify admin privileges even though Filament gates access.
        // This prevents accidental exposure if the method is called from a non-Filament context.
        if (! app(ScopedRoleService::class)->isGlobalAdmin($admin)) {
            Log::warning('Unauthorized attendance admin override attempt', [
                'admin_id' => $admin->id,
                'participant_id' => $participant->id,
            ]);

            return ['success' => false, 'reason' => 'Only administrators can override attendance'];
        }

        // Validate: participant must have been disputed (unless called as direct override)
        if ($requireDispute && $participant->attendance_disputed_at === null) {
            return ['success' => false, 'reason' => 'Participant has not disputed their attendance'];
        }

        $game = $participant->game;

        if ($game === null) {
            return ['success' => false, 'reason' => 'Game not found'];
        }

        $oldStatus = $participant->attendance_status;

        DB::transaction(function () use ($participant, $newStatus, $admin, $overrideReason, $game, $oldStatus) {
            // Create an admin override report record
            $game->attendanceReports()->create([
                'reporter_id' => $admin->id,
                'reported_id' => $participant->user_id,
                'status' => $newStatus->value,
                'weight_applied' => 1.0,
                'is_corroborated' => true,
                'quarantined' => false,
                'reason' => 'Admin override: '.$overrideReason,
            ]);

            // Apply the new status
            $participant->forceFill([
                'attendance_status' => $newStatus,
                'attendance_reported_at' => now(),
                'attendance_weight' => ReliabilityScoreService::WEIGHTS[$newStatus->value],
                'attendance_disputed_at' => null, // Clear dispute flag
            ])->save();

            // Trigger reliability recalculation
            $this->reliabilityService->recomputeAfterAttendance($participant);

            Log::info('Attendance admin-resolved after dispute', [
                'game_id' => $game->id,
                'participant_id' => $participant->id,
                'user_id' => $participant->user_id,
                'admin_id' => $admin->id,
                'old_status' => $oldStatus?->value,
                'new_status' => $newStatus->value,
                'reason' => $overrideReason,
            ]);
        });

        // Forward the admin-overridden outcome to reliability analytics.
        app(PostHogAnalytics::class)->captureAttendanceOutcome($participant, $newStatus, 'admin_override');

        // Notify the affected user of the dispute resolution (via NotificationService
        // to respect channel preferences, block-list, and push dispatch)
        $wasNoShow = $oldStatus === AttendanceStatus::NoShow;
        $resolutionKey = ($wasNoShow && $newStatus !== AttendanceStatus::NoShow)
            ? 'resolved_favor'
            : 'upheld';

        try {
            if ($participant->user !== null) {
                app(NotificationService::class)->send(
                    $participant->user,
                    new DisputeResolved($game, $resolutionKey),
                    NotificationCategory::DisputeResolved,
                );
            }
        } catch (\Throwable $e) {
            Log::warning('Failed to send DisputeResolved notification', [
                'user_id' => $participant->user_id,
                'game_id' => $game->id,
                'error' => $e->getMessage(),
            ]);
        }

        return ['success' => true, 'reason' => 'Attendance override applied'];
    }
}
