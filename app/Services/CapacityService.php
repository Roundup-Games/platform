<?php

namespace App\Services;

use App\Dto\CapacityChangeResult;
use App\Dto\CapacityUpdateResult;
use App\Dto\DemotionPreview;
use App\Dto\DemotionResult;
use App\Enums\GameStatus;
use App\Enums\NotificationCategory;
use App\Enums\ParticipantRole;
use App\Enums\ParticipantStatus;
use App\Exceptions\AgreementLockedCapacityDecrease;
use App\Exceptions\DemotionRequiresConfirmation;
use App\Models\Game;
use App\Models\GameParticipant;
use App\Models\User;
use App\Notifications\SeatDemoted;
use App\Services\Edit\AgreementEditService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Single entry point for host-initiated max_players changes on a Game.
 *
 * Capacity adjustment has three distinct shapes:
 *  - **increase**: raise max_players, then auto-fill the newly-opened slots
 *    from the waitlist (promotees land in Pending — existing confirmation
 *    semantics, MEM661).
 *  - **silent decrease**: lower max_players while still at/above the approved
 *    count — no roster change, purely a limit tightening.
 *  - **decrease below approved count**: requires explicit confirmation because
 *    one or more approved players must be demoted. {@see decrease()} refuses
 *    with a {@see DemotionRequiresConfirmation} exception; the LIFO demotion
 *    itself is handled by {@see previewDemotion()} (pure read for the confirm
 *    UI) and {@see demote()} (the write, invoked on confirm).
 *
 * Every change happens inside a `DB::transaction` with a `lockForUpdate()` on
 * the Game row, serialising concurrent capacity edits against every other
 * waitlist/participant write path that also locks the entity row (the same
 * convention as {@see WaitlistService::promoteNext()}).
 */
class CapacityService
{
    public function __construct(
        private readonly WaitlistService $waitlist,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * Host-driven capacity change — the single routing decision point.
     *
     * Owns the state machine previously inlined (~146 LOC) in
     * GameDetail::updateCapacity(): the validation rules and messages
     * (zero, 2..30 range, min_players floor, demotion reason cap), the
     * terminal-state guard, the agreement lock, and the three-way branch:
     *  - increase (newMax > current) → {@see increase()};
     *  - decrease on an agreement-locked game → LOCKED, before any branch is
     *    entered ({@see Game::isAgreementLocked()}, decision D314): capacity is
     *    part of what the confirmed participants agreed to (D313 Tier 1). Read
     *    once here, unlocked, and again by {@see writeDecrease()} on the row it
     *    locks — an approval can land between the two reads;
     *  - silent decrease (newMax <= current but still at/above the approved
     *    count) → {@see decrease()};
     *  - decrease below the approved count → two-phase confirm: the first
     *    call returns NEEDS_CONFIRMATION carrying a {@see DemotionPreview};
     *    the confirming call ($confirmed + non-empty reason) validates the
     *    reason and runs the LIFO {@see demote()}.
     *
     * The lock makes the last two branches an owner-only affair: every game
     * with an approved non-owner participant is locked, so only a game nobody
     * but the owner sits on still reaches decrease() — and there a decrease
     * stays silent (the owner is exempt and is the only approved seat).
     *
     * The calling component keeps ONLY the surface mapping — authorize,
     * addError, session flash (via the returned flash key), confirm-modal
     * arming — and computes $confirmed from its own armed-modal state. The
     * server never trusts the client-side preview: demote() recomputes the
     * displaced set under a lockForUpdate transaction.
     *
     * @param  User  $actor  The host performing the change (demote-path audit logging).
     * @param  string|null  $reason  Host-supplied demotion reason (confirming calls only).
     * @param  bool  $confirmed  Whether this is the confirming call of a two-phase decrease.
     */
    public function update(Game $game, int $newMax, User $actor, ?string $reason = null, bool $confirmed = false): CapacityUpdateResult
    {
        $reason = trim((string) $reason);

        // GUARD — no capacity edits after completion or attendance resolution.
        if ($game->status === GameStatus::Completed || $game->attendance_resolved_at !== null) {
            return new CapacityUpdateResult(
                outcome: CapacityUpdateResult::REFUSED,
                errorKey: 'games.error_capacity_game_completed',
            );
        }

        // Explicitly reject 0 before range validation: HasCapacity treats 0
        // as "unlimited", so a host sending 0 would silently flip a bounded
        // game to unlimited — a distinct error key from the generic range message.
        if ($newMax === 0) {
            return new CapacityUpdateResult(
                outcome: CapacityUpdateResult::INVALID_MAX,
                newMax: $newMax,
                errorKey: 'games.error_capacity_zero_invalid',
            );
        }

        // Range validation — integer within CreateGame parity range (2..30).
        $validator = Validator::make(
            ['capacityNewMax' => $newMax],
            ['capacityNewMax' => ['required', 'integer', 'min:2', 'max:30']],
            [
                'capacityNewMax.required' => 'games.error_capacity_range',
                'capacityNewMax.integer' => 'games.error_capacity_range',
                'capacityNewMax.min' => 'games.error_capacity_range',
                'capacityNewMax.max' => 'games.error_capacity_range',
            ],
        );

        if ($validator->fails()) {
            return new CapacityUpdateResult(
                outcome: CapacityUpdateResult::INVALID_MAX,
                newMax: $newMax,
                errorKey: $validator->errors()->first('capacityNewMax'),
            );
        }

        // Reject newMax below the game's min_players — reuses the existing
        // key so the message stays consistent with the create/edit flows.
        if ($newMax < $game->min_players) {
            return new CapacityUpdateResult(
                outcome: CapacityUpdateResult::INVALID_MAX,
                newMax: $newMax,
                errorKey: 'games.error_min_players_cannot_exceed_max_players',
            );
        }

        $currentMax = (int) $game->max_players;

        // The capacity the game holds now, as the three-way branch compares
        // it. HasCapacity reads 0 as unlimited, so a game that carries it holds
        // more than any finite cap: capping it is a decrease, never a raise.
        $currentCapacity = $currentMax > 0 ? $currentMax : PHP_INT_MAX;

        // AGREEMENT LOCK (D314, D313 Tier 1) — a DECREASE takes back part of
        // what the confirmed participants agreed to, so it is refused once the
        // game has ever had a confirmed non-owner participant. Ordered AFTER
        // the value validation on purpose: a bad max still reports
        // INVALID_MAX, the more actionable message. And BEFORE the branch
        // routing, so neither the silent decrease nor the confirm/demote flow
        // is ever entered on a locked game — nothing is written. An increase
        // is untouched: it only ever opens seats.
        //
        // This is the unlocked read. It keeps a locked game out of every branch
        // without taking a lock, but it cannot be the only one: an approval can
        // land right after it. writeDecrease() therefore decides again on the
        // row it locks, before either write runs, with the same outcome.
        if ($newMax < $currentCapacity && $game->isAgreementLocked()) {
            return $this->agreementLocked($game, $currentMax, $newMax);
        }

        // INCREASE path — raise + auto-promote from the waitlist. The
        // locked terminal-state guard inside increase() can still trip when
        // the game completes between update()'s unlocked guard and the
        // locked re-read — surface it as REFUSED, never as a 500.
        if ($newMax > $currentCapacity) {
            try {
                $change = $this->increase($game, $newMax);
            } catch (\DomainException) {
                return new CapacityUpdateResult(
                    outcome: CapacityUpdateResult::REFUSED,
                    errorKey: 'games.error_capacity_game_completed',
                );
            }
            $max = $change->newMax ?? $newMax;

            return new CapacityUpdateResult(
                outcome: CapacityUpdateResult::INCREASED,
                newMax: $max,
                promotedCount: $change->promotedCount,
                flashKey: match ($change->promotedCount) {
                    0 => 'games.flash_capacity_increased_none',
                    1 => 'games.flash_capacity_increased_one',
                    default => 'games.flash_capacity_increased_many',
                },
                flashParams: $change->promotedCount > 1
                    ? ['max' => $max, 'count' => $change->promotedCount]
                    : ['max' => $max],
            );
        }

        // No change.
        if ($newMax === $currentCapacity) {
            return new CapacityUpdateResult(
                outcome: CapacityUpdateResult::UNCHANGED,
                newMax: $newMax,
            );
        }

        // DECREASE path. previewDemotion() is a pure read — use it to decide
        // silent vs. demote without a second locked transaction.
        $preview = $this->previewDemotion($game, $newMax);

        // Silent decrease (above/equal approved count) — no roster change.
        // Guard with requestedDisplaced === 0 (not just actualDemotionCount
        // === 0) because the all-exempt overflow case (requested > 0,
        // demotable = 0) would call decrease() with newMax < approvedCount
        // and hit DemotionRequiresConfirmation uncaught. In that case, fall
        // through to the confirm flow so the host sees the preview and
        // demote() runs.
        if ($preview->actualDemotionCount === 0 && $preview->requestedDisplaced === 0) {
            // previewDemotion() read without a lock: between that snapshot and
            // decrease()'s locked re-read, approvals can grow (invite accept,
            // waitlist promotion) past $newMax — decrease() then throws
            // DemotionRequiresConfirmation, which must surface as the confirm
            // flow, not escape as an exception. Same for the terminal-state
            // race (completed / attendance resolved under the lock).
            try {
                $this->writeDecrease($game, $newMax, fn () => $this->decrease($game, $newMax));
            } catch (AgreementLockedCapacityDecrease) {
                // An approval landed between the unlocked read above and the
                // locked one: the decrease is a Tier-1 change now.
                $game->refresh();

                return $this->agreementLocked($game, (int) $game->max_players, $newMax);
            } catch (DemotionRequiresConfirmation) {
                return new CapacityUpdateResult(
                    outcome: CapacityUpdateResult::NEEDS_CONFIRMATION,
                    newMax: $newMax,
                    preview: $this->previewDemotion($game, $newMax),
                );
            } catch (\DomainException) {
                return new CapacityUpdateResult(
                    outcome: CapacityUpdateResult::REFUSED,
                    errorKey: 'games.error_capacity_game_completed',
                );
            }

            return new CapacityUpdateResult(
                outcome: CapacityUpdateResult::DECREASED,
                newMax: $newMax,
                flashKey: 'games.flash_capacity_decreased',
                flashParams: ['max' => $newMax],
            );
        }

        // Below-approved decrease — requires explicit confirmation. First
        // call (no reason / modal not armed): return the preview for arming.
        if (! $confirmed) {
            return new CapacityUpdateResult(
                outcome: CapacityUpdateResult::NEEDS_CONFIRMATION,
                newMax: $newMax,
                preview: $preview,
            );
        }

        // Confirming call: validate the reason before dispatching. It is
        // persisted into the notifications.data JSON, rendered in email, and
        // sent as a push body, so cap it (parity with
        // attendanceReports.*.reason -> max:500) to keep notification
        // row/payload sizes bounded.
        //
        // Reached only by a roster that is above the new maximum WITHOUT being
        // agreement-locked. Every approved row production writes carries an
        // approved_at, and such a roster returns LOCKED above, before the
        // reason is read. What is left is a roster whose approved rows predate
        // the stamp or were written past the model — so this, like demote()
        // below, guards that data; it is not a path a host normally walks.
        $reasonValidator = Validator::make(
            ['capacityReason' => $reason],
            ['capacityReason' => ['required', 'string', 'max:500']],
            [
                'capacityReason.required' => 'games.error_capacity_reason_required',
                'capacityReason.max' => 'games.error_capacity_reason_too_long',
            ],
        );

        if ($reasonValidator->fails()) {
            return new CapacityUpdateResult(
                outcome: CapacityUpdateResult::INVALID_REASON,
                newMax: $newMax,
                errorKey: $reasonValidator->errors()->first('capacityReason'),
            );
        }

        try {
            $demotion = $this->writeDecrease($game, $newMax, fn () => $this->demote($game, $newMax, $reason, $actor));
        } catch (AgreementLockedCapacityDecrease) {
            // The confirm modal was armed on an unlocked game; the roster grew
            // and locked it before the host confirmed.
            $game->refresh();

            return $this->agreementLocked($game, (int) $game->max_players, $newMax);
        } catch (\DomainException) {
            // Game became completed/resolved between preview and confirm.
            return new CapacityUpdateResult(
                outcome: CapacityUpdateResult::REFUSED,
                errorKey: 'games.error_capacity_game_completed',
            );
        }

        return new CapacityUpdateResult(
            outcome: CapacityUpdateResult::DEMOTED,
            newMax: $newMax,
            demotedCount: $demotion->demotedCount,
            // Zero displacements is reachable: the all-exempt confirm flow
            // (owner + manually promoted only) demotes nobody under the CAP
            // rule — the flash must state the new maximum only, not claim a
            // player moved to the waitlist.
            flashKey: match ($demotion->demotedCount) {
                0 => 'games.flash_capacity_decreased',
                1 => 'games.flash_capacity_demoted_one',
                default => 'games.flash_capacity_demoted_many',
            },
            flashParams: $demotion->demotedCount > 1
                ? ['max' => $newMax, 'count' => $demotion->demotedCount]
                : ['max' => $newMax],
        );
    }

    /**
     * Raise max_players and auto-promote waitlisted players to fill the new slots.
     *
     * Promotees land in Pending (pending confirmation) via the existing
     * type-agnostic {@see WaitlistService::promoteAllOnCancel()} machinery —
     * identical to the post-cancellation fill path.
     *
     * An increase is a Tier-2 change (D313): editable, participants notified.
     * It is announced to the approved players after the commit through the
     * owner path's own fan-out, so a player is told the same thing whether the
     * host raised the cap here or through the edit mode.
     *
     * @param  int  $newMax  The new max_players; must be >= 1 (0 means
     *                       "unlimited" elsewhere in the system, which is never
     *                       a valid result of an increase).
     *
     * @throws \InvalidArgumentException if $newMax is less than 1.
     * @throws \DomainException if the game is Completed or attendance-resolved
     *                          (locked guard; update() maps this to REFUSED).
     */
    public function increase(Game $game, int $newMax): CapacityChangeResult
    {
        // Service-level guard against the 0=unlimited footgun. Even if the
        // Livewire layer (T04) also validates, the service is the canonical
        // boundary for this invariant.
        $this->assertValidMax($newMax);

        $change = DB::transaction(function () use ($game, $newMax) {
            // Re-fetch the locked row to serialise against concurrent capacity
            // edits and other entity-row lockers.
            /** @var Game $locked */
            $locked = Game::where('id', $game->id)->lockForUpdate()->firstOrFail();

            // Terminal-state guard — parity with demote(). The Livewire layer
            // also checks this, but the service is the canonical boundary for
            // capacity mutations; a completed or attendance-resolved game must
            // reject every max_players change, not just demote().
            if ($locked->status === GameStatus::Completed || $locked->attendance_resolved_at !== null) {
                throw new \DomainException(
                    'Cannot adjust capacity on a completed game or after attendance has been resolved.'
                );
            }

            $oldMax = $locked->max_players;

            // Promotees land in Pending, so count Pending rows before/after to
            // measure how many waitlisted players were auto-promoted.
            $pendingBefore = $this->pendingCount($locked);

            $locked->update(['max_players' => $newMax]);

            // capacity-increase: fill the newly-opened slots from the waitlist.
            // promoteAllOnCancel() opens (newMax - approvedCount) slots and
            // promotes that many waitlisted players (or until the queue empties).
            $this->waitlist->promoteAllOnCancel($locked);

            $promotedCount = max(0, $this->pendingCount($locked) - $pendingBefore);

            Log::info('capacity.increase', [
                'entity_id' => $locked->id,
                'old_max' => $oldMax,
                'new_max' => $newMax,
                'promoted_count' => $promotedCount,
            ]);

            return new CapacityChangeResult($oldMax, $newMax, $promotedCount);
        });

        // After the commit, and with the row as it now stands.
        $game->refresh();

        app(AgreementEditService::class)->notifyParticipants($game, ['max_players']);

        return $change;
    }

    /**
     * Lower max_players.
     *
     * This is the **silent** branch only: when $newMax remains at or above the
     * current approved-participant count, the roster is unaffected and the
     * change is a pure limit tightening. When $newMax would fall below the
     * approved count, this throws {@see DemotionRequiresConfirmation} so the
     * Livewire layer (T04) can surface a confirm modal; the actual LIFO
     * demotion is implemented in {@see demote()}.
     *
     * This method is deliberately NOT modified by T03's demotion work — T02's
     * contract (silent above approved, throw below approved) and T02's test
     * case (f) stay valid. The Livewire layer routes: increase() up,
     * decrease() for silent-down, previewDemotion()+demote() for below-approved.
     *
     * @throws DemotionRequiresConfirmation if $newMax < approved participant count.
     * @throws \DomainException if the game is Completed or attendance-resolved
     *                          (locked guard, parity with increase()/demote()).
     */
    public function decrease(Game $game, int $newMax): CapacityChangeResult
    {
        // Service-level guard — mirrors increase(). The Livewire layer rejects
        // 0, but the service owns this invariant (decreasing to 0 would demote
        // everyone then flip the game to unlimited via HasCapacity's 0=unlimited
        // convention, which is never a valid result of a capacity change).
        $this->assertValidMax($newMax);

        return DB::transaction(function () use ($game, $newMax) {
            /** @var Game $locked */
            $locked = Game::where('id', $game->id)->lockForUpdate()->firstOrFail();

            // Terminal-state guard — parity with increase()/demote(). A
            // completed or attendance-resolved game must reject every
            // max_players change, including a silent decrease (the unlocked
            // guard in update() alone leaves the post-lock race open).
            if ($locked->status === GameStatus::Completed || $locked->attendance_resolved_at !== null) {
                throw new \DomainException(
                    'Cannot adjust capacity on a completed game or after attendance has been resolved.'
                );
            }

            $oldMax = $locked->max_players;
            $approvedCount = $locked->approvedParticipantCount();

            // Silent decrease: the limit stays at/above the seated roster, so
            // no one is displaced.
            if ($newMax >= $approvedCount) {
                $locked->update(['max_players' => $newMax]);

                Log::info('capacity.decrease', [
                    'entity_id' => $locked->id,
                    'old_max' => $oldMax,
                    'new_max' => $newMax,
                    'displaced_count' => 0,
                ]);

                return new CapacityChangeResult($oldMax, $newMax, 0);
            }

            // Below the approved count — demotion requires explicit confirmation.
            // The Livewire layer catches this to show the confirm modal, then
            // calls previewDemotion() to render it and demote() on confirm.
            throw new DemotionRequiresConfirmation($approvedCount, $newMax);
        });
    }

    /**
     * Pure read for the capacity-decrease confirm UI: who would be displaced,
     * who is exempt, and the effective count under the CAP rule.
     *
     * Performs NO writes and takes no lock — it snapshots the current roster
     * so the host can see the consequence before confirming. {@see demote()}
     * re-selects the set under a lock at confirm time (the roster may shift
     * between preview and confirm if a player leaves/joins concurrently).
     *
     * The CAP rule: if the host requests more demotions than demotable
     * players exist, only the demotable set is actually demoted. The owner
     * and manually-promoted players are intentionally allowed to sit
     * over-capacity per manuallyPromote's "capacity is not enforced" contract
     * — {@see DemotionPreview} surfaces this so the host is not surprised.
     */
    public function previewDemotion(Game $game, int $newMax): DemotionPreview
    {
        $approvedCount = $game->approvedParticipantCount();
        $requested = max(0, $approvedCount - $newMax);

        $demotable = $this->demotableParticipants($game);
        $exempt = $this->exemptParticipants($game);

        $actual = min($requested, $demotable->count());

        $wouldDemote = $demotable->take($actual)->map(fn (GameParticipant $p) => [
            'id' => $p->id,
            'name' => $p->user->name ?? '',
            'approved_at' => $p->approved_at?->toIso8601String(),
        ])->values()->all();

        $exemptRows = $exempt->map(fn (GameParticipant $p) => [
            'id' => $p->id,
            'name' => $p->user->name ?? '',
            'reason' => $p->role === ParticipantRole::Owner ? 'owner' : 'manually_promoted',
        ])->values()->all();

        return new DemotionPreview(
            requestedDisplaced: $requested,
            demotableCount: $demotable->count(),
            actualDemotionCount: $actual,
            wouldDemote: $wouldDemote,
            exempt: $exemptRows,
        );
    }

    /**
     * Demote the most-recently-approved non-exempt players to Waitlisted and
     * lower max_players, after the host has confirmed via the preview modal.
     *
     * Selection — approved-time LIFO with two exemptions:
     *  - non-exempt Approved players (role != Owner AND promoted_manually = false)
     *    ordered approved_at DESC (most-recently-approved demoted first);
     *  - exempt: the owner (role = Owner) and manually-promoted players
     *    (promoted_manually = true) are never demoted — they may sit over the
     *    new cap per manuallyPromote's contract.
     *
     * Each demoted player is moved to Waitlisted with their ORIGINAL
     * waitlisted_at preserved (front-of-queue, fair priority — they had a seat
     * and lost it involuntarily); when waitlisted_at was null (e.g. a directly
     * invited player who was never waitlisted) it is set to now() for
     * deterministic back-of-queue ordering (decision D108). attendance_status
     * is cleared defensively.
     *
     * Guards: throws {@see \DomainException} if the game is already Completed
     * or has attendance_resolved_at set — demoting post-resolution is
     * nonsensical (the player already has a stamped status) and would break
     * the verified-zero-reliability-penalty guarantee.
     *
     * Notifications are dispatched OUTSIDE the transaction (after commit),
     * each wrapped in try/catch+Log so a notification failure can never roll
     * back the demotion (mirrors {@see WaitlistService::notifyPromotion}).
     *
     * @param  string  $reason  Host-supplied reason shown in the SeatDemoted notification.
     * @param  User  $actor  The host performing the demotion (audit log only; block-list checks use the game owner via {@see SeatDemoted::getActor()}).
     *
     * @throws \DomainException if the game is Completed or attendance is already resolved.
     */
    public function demote(Game $game, int $newMax, string $reason, User $actor): DemotionResult
    {
        // Service-level guard — mirrors increase()/decrease().
        $this->assertValidMax($newMax);

        // The displaced set + exempt count are produced inside the transaction
        // and returned so notifications can fan out AFTER commit.
        [$displaced, $exemptCount] = DB::transaction(function () use ($game, $newMax, $actor) {
            /** @var Game $locked */
            $locked = Game::where('id', $game->id)->lockForUpdate()->firstOrFail();

            // GUARDS — demoting post-completion/post-resolution is nonsensical
            // and would undermine the zero-reliability-penalty guarantee.
            if ($locked->status === GameStatus::Completed) {
                Log::info('capacity.demotion_refused', [
                    'entity_id' => $locked->id,
                    'reason' => 'completed',
                ]);

                throw new \DomainException('Cannot adjust capacity on a completed game.');
            }

            if ($locked->attendance_resolved_at !== null) {
                Log::info('capacity.demotion_refused', [
                    'entity_id' => $locked->id,
                    'reason' => 'resolved',
                ]);

                throw new \DomainException('Cannot adjust capacity after attendance has been resolved.');
            }

            $oldMax = $locked->max_players;
            $approvedCount = $locked->approvedParticipantCount();
            $requested = max(0, $approvedCount - $newMax);

            // Re-select the demote set exactly as previewDemotion (LIFO
            // approved_at DESC, exemptions), under the lock.
            $demotable = $this->demotableParticipants($locked);
            $exempt = $this->exemptParticipants($locked);
            $actual = min($requested, $demotable->count());

            /** @var Collection<int, GameParticipant> $toDemote */
            $toDemote = $demotable->take($actual)->values();

            foreach ($toDemote as $p) {
                // Preserve original waitlisted_at (front-of-queue, fair priority);
                // when null (never-waitlisted) set to now() for deterministic
                // back-of-queue ordering (decision D108). Clear attendance_status
                // defensively — it should not exist pre-game, but be safe.
                $p->update([
                    'status' => ParticipantStatus::Waitlisted->value,
                    'attendance_status' => null,
                    'waitlisted_at' => $p->waitlisted_at ?? now(),
                ]);
            }

            $locked->update(['max_players' => $newMax]);

            Log::info('capacity.decrease', [
                'entity_id' => $locked->id,
                'old_max' => $oldMax,
                'new_max' => $newMax,
                'displaced_count' => $toDemote->count(),
                'exempt_count' => $exempt->count(),
                'actor_id' => $actor->id,
            ]);

            return [$toDemote, $exempt->count()];
        });

        // Dispatch SeatDemoted notifications OUTSIDE the transaction (after
        // commit) so a dispatch failure cannot roll back the demotion. Each is
        // wrapped in try/catch+Log (capacity.notification_failed) — mirrors
        // WaitlistService::notifyPromotion. NotificationService::send also
        // catches internally, but this provides a capacity-specific audit
        // channel and protects against future changes to that service.
        foreach ($displaced as $p) {
            $user = $p->user;

            if ($user === null) {
                continue;
            }

            try {
                $this->notifications->send(
                    $user,
                    new SeatDemoted($game, $reason),
                    NotificationCategory::SeatDemoted,
                );
            } catch (\Throwable $e) {
                Log::warning('capacity.notification_failed', [
                    'participant_id' => $p->id,
                    'user_id' => $user->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return new DemotionResult(
            demotedCount: $displaced->count(),
            demoted: $displaced->map(fn (GameParticipant $p) => $p->id)->all(),
            exemptCount: $exemptCount,
        );
    }

    /**
     * Select the demotable set: non-exempt Approved players ordered
     * approved_at DESC (most-recently-approved first). Null approved_at sorts
     * last (defensive — T01 backfills all approved rows, so this is a guard
     * against future regressions, demoting the unknown-time rows least readily).
     *
     * @return Collection<int, GameParticipant>
     */
    private function demotableParticipants(Game $game): Collection
    {
        return $game->participants()
            ->where('status', ParticipantStatus::Approved->value)
            ->where('role', '!=', ParticipantRole::Owner->value)
            ->where('promoted_manually', false)
            ->orderByRaw('approved_at IS NULL ASC, approved_at DESC')
            ->with('user')
            ->get();
    }

    /**
     * Select the exempt set: Approved players that are never demoted — the
     * owner (role = Owner) and manually-promoted players (promoted_manually = true).
     *
     * @return Collection<int, GameParticipant>
     */
    private function exemptParticipants(Game $game): Collection
    {
        return $game->participants()
            ->where('status', ParticipantStatus::Approved->value)
            ->where(function ($query) {
                $query->where('role', ParticipantRole::Owner->value)
                    ->orWhere('promoted_manually', true);
            })
            ->with('user')
            ->get();
    }

    /**
     * Count Pending participants for an entity (fresh query inside the lock).
     */
    private function pendingCount(Game $game): int
    {
        return $game->participants()
            ->where('status', ParticipantStatus::Pending->value)
            ->count();
    }

    /**
     * Run one decrease write under a hold of the game row, after deciding the
     * agreement lock on that row (D314).
     *
     * update()'s own lock read is unlocked, and an approval can land between
     * it and the write. Here the row is locked first — so every approval path,
     * which takes the same row, has either committed and is seen, or waits for
     * the write — and the lock is read from the row under it. The hold lasts
     * through $write: decrease() and demote() are the mechanism and assume a
     * game the host-facing path has cleared, which is why the decision lives
     * here and not in them.
     *
     * @param  int  $newMax  The max the host asked for: only a decrease relative to the row is a Tier-1 change.
     * @param  callable():TWriteResult  $write
     * @return TWriteResult
     *
     * @throws AgreementLockedCapacityDecrease When the row under the lock is agreement-locked. update() maps it to LOCKED.
     * @throws DemotionRequiresConfirmation|\DomainException Whatever $write throws — decrease() and demote() throw these, and update() maps them to its own outcomes.
     *
     * @template TWriteResult
     */
    private function writeDecrease(Game $game, int $newMax, callable $write): mixed
    {
        return DB::transaction(function () use ($game, $newMax, $write): mixed {
            /** @var Game $row */
            $row = Game::where('id', $game->id)->lockForUpdate()->firstOrFail();

            $rowCapacity = (int) $row->max_players > 0 ? (int) $row->max_players : PHP_INT_MAX;

            if ($newMax < $rowCapacity && $row->isAgreementLocked()) {
                throw new AgreementLockedCapacityDecrease;
            }

            return $write();
        });
    }

    /**
     * The LOCKED outcome of a decrease on an agreement-locked game (D314), with
     * its structured log line — one shape for the unlocked read in update()
     * and the locked one in writeDecrease().
     *
     * @param  int  $currentMax  The capacity the game holds now.
     * @param  int  $newMax  The lower max the host asked for.
     */
    private function agreementLocked(Game $game, int $currentMax, int $newMax): CapacityUpdateResult
    {
        Log::info('capacity.decrease_refused', [
            'entity_id' => $game->id,
            'reason' => 'agreement_locked',
            'old_max' => $currentMax,
            'new_max' => $newMax,
        ]);

        return new CapacityUpdateResult(
            outcome: CapacityUpdateResult::LOCKED,
            newMax: $newMax,
            errorKey: 'games.error_agreement_locked',
        );
    }

    /**
     * Reject any capacity change to a non-positive max_players.
     *
     * HasCapacity treats 0 as "unlimited" elsewhere in the system, so a 0
     * result of an increase/decrease/demote is never valid — it would
     * paradoxically flip a bounded game to unlimited (and, on demote,
     * displace every demotable player first). Enforced at every public entry
     * point so the Livewire layer's own validation is defense-in-depth, not
     * the load-bearing check.
     *
     * @throws \InvalidArgumentException if $newMax is less than 1.
     */
    private function assertValidMax(int $newMax): void
    {
        if ($newMax < 1) {
            throw new \InvalidArgumentException('max_players must be at least 1.');
        }
    }
}
