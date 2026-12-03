<?php

namespace App\Exceptions;

use App\Services\VenueIntakeService;
use RuntimeException;

/**
 * Thrown by {@see VenueIntakeService::resolveOrCreatePlace()}
 * when the key a host's form holds no longer names a candidate list: the key
 * is unknown, it expired (candidate lists live 30 minutes), or it was issued
 * to another member.
 *
 * Nothing is written when it is thrown. The key is the only thing the client
 * ever held, so there is nothing to fall back to: a save that receives it asks
 * the host to choose the place again.
 */
class VenueCandidateUnavailable extends RuntimeException
{
    public static function forKey(): self
    {
        return new self('The chosen place is no longer available.');
    }
}
