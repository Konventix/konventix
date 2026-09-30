<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Konventix\Sponsoring\Models\Sponsor;

/**
 * A block may name only sponsors of the page's own brand (event sponsors
 * design §7, brand isolation). Platform validates a page's blocks with the
 * page's brand in context (`ValidatesBlockComposition::withinBrand()`), so
 * `BrandScope` makes another brand's sponsor as absent as an unknown id.
 * Active or not does not matter here: a deactivated sponsor may stay in a
 * block and simply renders nothing (D-SPO-04).
 */
final class SponsorOfCurrentBrand implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! Sponsor::query()->whereKey($value)->exists()) {
            $fail(__('Pick a sponsor of this brand.'));
        }
    }
}
