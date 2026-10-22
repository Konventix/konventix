<?php

declare(strict_types=1);

namespace Konventix\Competition\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Konventix\Competition\Models\EventSummary;

/**
 * An event of the page's brand (the ambient brand while Platform saves the
 * page), as Competition's own `EventSummary` knows it — the competition list
 * block may name no other. `CompetitionOfCurrentBrand`'s rule for events.
 */
final class EventOfCurrentBrand implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! EventSummary::query()->where('event_id', $value)->exists()) {
            $fail(__('Pick an event of this brand.'));
        }
    }
}
