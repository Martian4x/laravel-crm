<?php

namespace Azimio\Messaging\Rules;

use Azimio\Messaging\Support\PhoneNormalizer;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Server-side half of the Phase 9.6.1 phone format rule.
 *
 * The browser-side rule exists so a user finds out about a typo while they
 * are still looking at the field. It is not validation: anything that is
 * not the form — the API, an import, a crafted POST — never runs it. Before
 * this rule the only check on a stored number was `max:32`, so "asdf" was
 * a perfectly storable phone number.
 *
 * Accepts what a Tanzanian contact field legitimately holds: local mobile
 * and landline numbers however they are spelled, and a foreign number that
 * is already unambiguous. Delegates the whole judgement to
 * PhoneNormalizer::normalizeContact() rather than carrying a regex of its
 * own, so the server and the SMS sender cannot disagree about what a
 * Tanzanian number is.
 */
class PlausiblePhone implements ValidationRule
{
    public function __construct(
        private readonly ?PhoneNormalizer $phones = null,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // Emptiness is `required`'s business, not a format question. A field
        // that is both optional and format-checked has to let blank through.
        if ($value === null || $value === '' || (is_string($value) && trim($value) === '')) {
            return;
        }

        if (! is_string($value) && ! is_numeric($value)) {
            $fail('messaging::app.phone.invalid')->translate();

            return;
        }

        $phones = $this->phones ?? app(PhoneNormalizer::class);

        if (! $phones->normalizeContact((string) $value)->isValid()) {
            $fail('messaging::app.phone.invalid')->translate();
        }
    }
}
