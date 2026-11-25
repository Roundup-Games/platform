<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown by {@see CapacityService::writeDecrease()} when the game row it just
 * locked is agreement-locked: the game has had a confirmed non-owner
 * participant (D314), so lowering max_players takes back part of what they
 * agreed to (D313, Tier 1).
 *
 * It exists for one interleaving. CapacityService::update() refuses a decrease
 * on a locked game from an unlocked read, and an approval can land right after
 * that read. writeDecrease() locks the row — which every approval path takes
 * as well — and reads the lock again from the row under it.
 *
 * Internal to those two methods: update() catches it and returns the LOCKED
 * outcome, the one the host is shown for any other decrease on a locked game.
 * decrease() and demote() do not throw it; they are the mechanism, and keep
 * their direct contract.
 */
class AgreementLockedCapacityDecrease extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Cannot decrease max_players on an agreement-locked game.');
    }
}
