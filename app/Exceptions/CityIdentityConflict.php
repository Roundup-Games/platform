<?php

namespace App\Exceptions;

use App\Services\CityRegistryService;
use RuntimeException;

/**
 * Thrown by {@see CityRegistryService::adoptCanonical()}
 * when giving a registry row a canonical identity would contradict an
 * identity the registry already holds — nothing is written then.
 *
 * Two cases, both guarded by the registry's single rule that it never
 * holds two rows for one OpenStreetMap object (D359): the row already
 * carries an identity, or another row already owns the lookup's object.
 * The message names the slug that stands in the way, so the one-time
 * rebuild command can report a group a human has to decide about.
 */
class CityIdentityConflict extends RuntimeException
{
    public static function rowAlreadyCanonical(string $slug): self
    {
        return new self("The city row {$slug} already carries a canonical identity.");
    }

    public static function objectOwnedBy(string $slug): self
    {
        return new self("Another city row ({$slug}) already owns this OpenStreetMap object.");
    }
}
