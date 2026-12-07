<?php

use App\Models\MembershipType;

it('shows a plan\'s price the way every amount on the platform is shown', function () {
    expect((new MembershipType)->forceFill(['price_cents' => 950])->formattedPrice())->toBe('€9.50');
});

it('shows a free plan as free, as every other free offer is shown', function () {
    expect((new MembershipType)->forceFill(['price_cents' => 0])->formattedPrice())->toBe(format_currency(0));
});
