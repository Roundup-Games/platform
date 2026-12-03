<?php

namespace App\Rules;

use App\Support\PhoneNumber;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A phone number App\Support\PhoneNumber can normalize (D364).
 *
 * Input without a country code is read as German; input carrying one is
 * read on its own terms, so an Austrian or Swiss number passes the same
 * rule. Blank input passes — pair the rule with `nullable` and let the
 * caller decide whether the field is required.
 *
 * The package's own rule is deliberately not used: it restricts numbers
 * to the configured countries unless ->international() is chained, which
 * would turn the Germany-first default into a Germany-only form.
 */
class PhoneNumberRule implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        if (! is_string($value) || PhoneNumber::normalize($value) === null) {
            $fail('events.error_enter_a_valid_phone_number')->translate();
        }
    }
}
