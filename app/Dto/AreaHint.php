<?php

namespace App\Dto;

use App\Models\City;
use App\Services\HomeAreaHint;
use Illuminate\Support\Collection;

/**
 * What a member arriving at the area screen is offered (D353): one hub to
 * confirm in a tap, the ranked list behind it, and which hint produced the
 * offer.
 *
 * Built by {@see HomeAreaHint}. It carries data only — the
 * registry's city rows and two codes — never a translated string: a view
 * translates, this object does not.
 */
final class AreaHint
{
    /**
     * @param  Collection<int, City>  $hubs  ranked: featured first, then most members, then the hint's own country, then by name
     * @param  string|null  $source  one of HomeAreaHint's SOURCE_* constants: what the offer rests on
     * @param  list<string>  $countryCodes  ISO alpha-3 codes the hint places the member in; empty when unknown
     */
    public function __construct(
        /** The hub a device cell resolved to, or null without a device cell. Never derived from a country or a timezone alone. */
        public readonly ?City $suggested,
        public readonly Collection $hubs,
        public readonly ?string $source,
        public readonly array $countryCodes,
    ) {}
}
