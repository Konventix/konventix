<?php

declare(strict_types=1);

namespace Konventix\Platform\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * A `brand_id` input on the admin host must name a brand this console user
 * may see (#163, design §4): every brand of the operator for an operator
 * user, a held brand for a brand user. Replaces `exists:brands,id`, which
 * let a brand user write under a sibling brand. Not applied to null: the
 * caller decides whether "no brand" (operator-wide) is allowed.
 */
final class VisibleBrand implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! app(ConsoleScope::class)->allows($value)) {
            $fail(__('That brand is not one you hold a role on.'));
        }
    }
}
