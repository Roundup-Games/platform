<?php

namespace App\Dto;

use App\Services\CapacityService;

/**
 * Outcome of a host-initiated max_players change routed through
 * {@see CapacityService::update()} — the single decision point for the
 * validation rules and the increase / silent-decrease branch previously
 * inlined in GameDetail::updateCapacity().
 *
 * The calling component maps an outcome to Livewire surface effects only
 * (field errors via addError, session flash); every decision — validation,
 * branch routing, flash-message selection — is made by the service, so the
 * component carries no capacity logic. Error and flash payloads are lang KEYS
 * (plus params), not translated strings: translation stays at the presentation
 * edge.
 *
 * The consumer's match must name every outcome that is not an applied change:
 * an unnamed one falls to its default arm, which reports an APPLIED change.
 */
class CapacityUpdateResult
{
    /** Raise applied; the newly-opened slots were auto-filled from the waitlist. */
    public const string INCREASED = 'increased';

    /** Silent decrease applied (newMax still at/above the approved count). */
    public const string DECREASED = 'decreased';

    /** newMax equals the current max — nothing changed. */
    public const string UNCHANGED = 'unchanged';

    /** Refused on terminal game state (completed / attendance resolved). */
    public const string REFUSED = 'refused';

    /** Decrease refused — the game is agreement-locked (D313 Tier 1), or the max is below the approved count (D340). */
    public const string LOCKED = 'locked';

    /** newMax failed validation — field error against capacityNewMax. */
    public const string INVALID_MAX = 'invalid_max';

    /**
     * @param  string  $outcome  One of the outcome constants above.
     * @param  int|null  $newMax  The requested newMax (set on every outcome that carries data).
     * @param  int  $promotedCount  Waitlisted players auto-promoted to Pending (INCREASED only).
     * @param  string|null  $errorKey  Lang key of the error message (REFUSED, LOCKED, INVALID_MAX).
     * @param  string|null  $flashKey  Lang key of the success flash (INCREASED, DECREASED).
     * @param  array<string, int|string>  $flashParams  Replacement params for $flashKey.
     */
    public function __construct(
        public readonly string $outcome,
        public readonly ?int $newMax = null,
        public readonly int $promotedCount = 0,
        public readonly ?string $errorKey = null,
        public readonly ?string $flashKey = null,
        public readonly array $flashParams = [],
    ) {}

    /**
     * The Livewire error-bag field this outcome reports against, if any —
     * lets the component stay free of outcome→field knowledge.
     */
    public function errorField(): ?string
    {
        return match ($this->outcome) {
            self::INVALID_MAX => 'capacityNewMax',
            default => null,
        };
    }

    /** Whether this outcome carries a field-level validation error. */
    public function isFieldError(): bool
    {
        return $this->errorField() !== null;
    }
}
