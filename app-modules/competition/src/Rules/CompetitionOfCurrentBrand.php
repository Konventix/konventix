<?php

declare(strict_types=1);

namespace Konventix\Competition\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Konventix\Competition\Models\Competition;

/**
 * A competition of the page's brand (the ambient brand while Platform saves
 * the page) — the "Competition prizes" block may name no other.
 * `SponsorOfCurrentBrand`'s rule for competitions.
 */
final class CompetitionOfCurrentBrand implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! Competition::query()->whereKey($value)->exists()) {
            $fail(__('Pick a competition of this brand.'));
        }
    }
}
