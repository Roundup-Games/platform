<?php

namespace App\Exceptions;

use Illuminate\Support\Str;
use RuntimeException;

/**
 * Thrown when an operation would drop a city hub that places are still
 * linked to. The City::deleting hook throws it; the admin's Delete actions
 * check the same condition beforehand and show the same wording.
 *
 * Members do not stand in the way of a deletion: a member is never deleted
 * with a hub, their home hub is cleared instead (users.home_city_id is ON
 * DELETE SET NULL — K023). Places do: the link refuses the delete, and a hub
 * that still has places is retired by merging it (CityMergeService), which
 * moves them. The message says so.
 */
class CityInUse extends RuntimeException
{
    private const ADVICE = 'Merge it into the hub they belong to instead.';

    public static function cannotDelete(int $places): self
    {
        return new self('This hub cannot be deleted while '.self::reason($places).'. '.self::ADVICE);
    }

    /**
     * What still points at the hub — without the advice, for listings.
     */
    public static function reason(int $places): string
    {
        return $places.' '.Str::plural('place', $places).' '.($places === 1 ? 'is' : 'are').' linked to it';
    }
}
