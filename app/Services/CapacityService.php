<?php

namespace App\Services;

use App\Dto\CapacityChangeResult;
use App\Dto\CapacityUpdateResult;
use App\Enums\GameStatus;
use App\Enums\ParticipantStatus;
use App\Exceptions\AgreementLockedCapacityDecrease;
use App\Models\Game;
use App\Services\Edit\AgreementEditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Single entry point for host-initiated max_players changes on a Game.
 *
 * Capacity adjustment has two shapes:
 *  - **increase**: raise max_players, then auto-fill the newly-opened slots
 *    from the waitlist (promotees land in Pending — existing confirmation
 *    semantics, MEM661).
 *  - **silent decrease**: lower max_players while still at/above the approved
 *    count — no roster change, purely a limit tightening.
 *
 * A decrease below the approved count is refused outright (D340): a capacity
 * change never moves a player off the roster. {@see update()} decides that
 * before any write; {@see decrease()} treats such a max as a caller bug.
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
    ) {}

    /**
     * Host-driven capacity change — the single routing decision point.
     *
     * Owns the state machine previously inlined (~146 LOC) in
     * GameDetail::updateCapacity(): the validation rules and messages
     * (zero, 2..30 range, min_players floor), the terminal-state guard, the
     * agreement lock, and the branch routing:
     *  - increase (newMax > current) → {@see increase()};
     *  - decrease on an agreement-locked game → LOCKED, before any branch is
     *    entered ({@see Game::isAgreementLocked()}, decision D314): capacity is
     *    part of what the confirmed participants agreed to (D313 Tier 1). Read
     *    once here, unlocked, and again by {@see writeDecrease()} on the row it
     *    locks — an approval can land between the two reads;
     *  - newMax equal to the current max → UNCHANGED, nothing written;
     *  - decrease below the approved count → LOCKED as well (D340): a capacity
     *    change never moves a player off the roster;
     *  - silent decrease (still at/above the approved count) → {@see decrease()}.
     *
     * The agreement lock keeps the decrease path an owner-only affair for every
     * roster production writes: each approved non-owner row carries approved_at
     * and locks the game. A roster whose approved rows predate the stamp is the
     * exception — unlocked, yet possibly above the new maximum — and that is
     * what the below-approved refusal covers.
     *
     * The calling component keeps ONLY the surface mapping — authorize,
     * addError, session flash (via the returned flash key); every decision —
     * validation, branch routing, flash-message selection — is made here, so
     * the component carries no capacity logic.
     */
    public function update(Game $game, int $newMax): CapacityUpdateResult
    {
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

        // The capacity the game holds now, as the routing compares it. HasCapacity
        // reads 0 as unlimited, so a game that carries it holds more than any
        // finite cap: capping it is a decrease, never a raise.
        $currentCapacity = $currentMax > 0 ? $currentMax : PHP_INT_MAX;

        // AGREEMENT LOCK (D314, D313 Tier 1) — a DECREASE takes back part of
        // what the confirmed participants agreed to, so it is refused once the
        // game has ever had a confirmed non-owner participant. Ordered AFTER
        // the value validation on purpose: a bad max still reports
        // INVALID_MAX, the more actionable message. And BEFORE the branch
        // routing, so the decrease path is never entered on a locked game —
        // nothing is written. An increase is untouched: it only ever opens
        // seats.
        //
        // This is the unlocked read. It keeps a locked game out of every branch
        // without taking a lock, but it cannot be the only one: an approval can
        // land right after it. writeDecrease() therefore decides again on the
        // row it locks, before either write runs, with the same outcome.
        if ($newMax < $currentCapacity && $game->isAgreementLocked()) {
            return $this->refuseDecrease($game, $currentMax, $newMax, 'agreement_locked');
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

        // DECREASE path. Below the approved count it is refused outright
        // (D340): a capacity change never moves a player off the roster. This
        // is the first statement of the path and follows the UNCHANGED check,
        // so a no-op stays UNCHANGED; it follows the agreement lock, so a
        // locked game is still reported as such.
        //
        // An unlocked read, like the lock's. An approval landing right after it
        // stamps approved_at, locks the game, and is caught by writeDecrease()
        // on the row it locks. Only a row written past the model (no
        // approved_at, so no lock) could grow the count without locking the
        // game; decrease() refuses such a max with a LogicException.
        if ($newMax < $game->approvedParticipantCount()) {
            return $this->refuseDecrease($game, $currentMax, $newMax, 'below_approved_count');
        }

        // Silent decrease (above/equal approved count) — no roster change.
        // decrease() re-reads the terminal state under its lock: a completion
        // between update()'s unlocked guard and that read must surface as
        // REFUSED, not escape as an exception.
        try {
            $this->writeDecrease($game, $newMax, fn () => $this->decrease($game, $newMax));
        } catch (AgreementLockedCapacityDecrease) {
            // An approval landed between the unlocked read above and the
            // locked one: the decrease is a Tier-1 change now.
            $game->refresh();

            return $this->refuseDecrease($game, (int) $game->max_players, $newMax, 'agreement_locked');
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

            // Terminal-state guard — parity with decrease(). The Livewire layer
            // also checks this, but the service is the canonical boundary for
            // capacity mutations; a completed or attendance-resolved game must
            // reject every max_players change, not just the increase.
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
     * change is a pure limit tightening. A max below the approved count is
     * refused by {@see update()} before this method is reached (D340) — a
     * capacity change never moves a player off the roster — so one that
     * arrives here is a caller bug, not a host-facing outcome.
     *
     * @throws \LogicException if $newMax is below the approved participant count.
     * @throws \DomainException if the game is Completed or attendance-resolved
     *                          (locked guard, parity with increase()).
     */
    public function decrease(Game $game, int $newMax): CapacityChangeResult
    {
        // Service-level guard — mirrors increase(). The Livewire layer rejects
        // 0, but the service owns this invariant (decreasing to 0 would flip
        // the game to unlimited via HasCapacity's 0=unlimited convention, which
        // is never a valid result of a capacity change).
        $this->assertValidMax($newMax);

        return DB::transaction(function () use ($game, $newMax) {
            /** @var Game $locked */
            $locked = Game::where('id', $game->id)->lockForUpdate()->firstOrFail();

            // Terminal-state guard — parity with increase(). A completed or
            // attendance-resolved game must reject every max_players change,
            // including a silent decrease (the unlocked guard in update()
            // alone leaves the post-lock race open).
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

            // Below the approved count: update() refuses this before calling
            // (D340), so a max that gets here is a caller bug — named in the
            // message by the two counts it got wrong.
            throw new \LogicException(
                "Cannot decrease max_players to {$newMax}: the game has {$approvedCount} approved participants."
            );
        });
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
     * through $write: decrease() is the mechanism and assumes a game the
     * host-facing path has cleared, which is why the decision lives here and
     * not in it.
     *
     * @param  int  $newMax  The max the host asked for: only a decrease relative to the row is a Tier-1 change.
     * @param  callable():TWriteResult  $write
     * @return TWriteResult
     *
     * @throws AgreementLockedCapacityDecrease When the row under the lock is agreement-locked. update() maps it to LOCKED.
     * @throws \LogicException|\DomainException Whatever $write throws — decrease() throws the first for a caller bug, which update() lets escape, and the second for the terminal state, which update() maps to REFUSED.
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
     * The LOCKED outcome of a refused decrease, with its structured log line —
     * one shape for the three places it is decided: the agreement lock from
     * update()'s unlocked read and from writeDecrease()'s locked one (D314),
     * and a max below the approved count (D340).
     *
     * @param  int  $currentMax  The capacity the game holds now.
     * @param  int  $newMax  The lower max the host asked for.
     * @param  string  $reason  The log line's reason: 'agreement_locked' or 'below_approved_count'.
     */
    private function refuseDecrease(Game $game, int $currentMax, int $newMax, string $reason): CapacityUpdateResult
    {
        Log::info('capacity.decrease_refused', [
            'entity_id' => $game->id,
            'reason' => $reason,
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
     * result of an increase/decrease is never valid — it would paradoxically
     * flip a bounded game to unlimited. Enforced at every public entry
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
