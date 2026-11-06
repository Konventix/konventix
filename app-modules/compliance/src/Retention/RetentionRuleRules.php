<?php

declare(strict_types=1);

namespace Konventix\Compliance\Retention;

use Closure;
use Illuminate\Validation\Rule;
use Konventix\Compliance\Enums\RetentionClockStart;
use Konventix\Compliance\Models\RetentionRule;

/**
 * The one set of rules a retention rule is validated against, for the console
 * form and the token API alike (#698, #740): a category nobody discharges
 * would save, show as active and delete nothing, so only a category a module
 * registered is accepted, on the clock its listener acts on. A rule that
 * already exists keeps the category and clock it has, so rows from before the
 * check stay editable (switching one off, say).
 */
final class RetentionRuleRules
{
    public function __construct(private readonly RetentionCategoryRegistry $registry) {}

    /**
     * Rules for the snake_case fields `data_category`, `retention_months`,
     * `clock_start`, `description` and `active`. The brand is the caller's.
     *
     * @return array<string, list<mixed>>
     */
    public function rules(string $category, ?RetentionRule $existing = null): array
    {
        $registry = $this->registry;
        $keepsLegacyRow = $existing !== null
            && $existing->data_category === $category
            && ! $registry->has($category);

        return [
            'data_category' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9]+(\-[a-z0-9]+)*(\.[a-z0-9]+(\-[a-z0-9]+)*)+$/',
                $keepsLegacyRow ? 'in:'.$category : Rule::in(array_keys($registry->all()))],
            // A zero-month rule would delete on the next sweep, which is
            // never what someone means by "set a retention period".
            'retention_months' => ['required', 'integer', 'min:1', 'max:600'],
            // The clock a category's listener acts on is the only one that
            // deletes anything (see `RetentionCategoryRegistry`).
            'clock_start' => ['required', 'in:record_age,event_concluded',
                function (string $attribute, mixed $value, Closure $fail) use ($registry, $existing, $category): void {
                    $expected = $registry->clockStartOf($category);

                    if ($expected !== null && $value !== $expected->value && ! ($existing?->data_category === $category && $existing->clock_start->value === $value)) {
                        $fail(__('This category only works with the clock ":clock".', ['clock' => __($expected === RetentionClockStart::RecordAge ? 'Age of each record' : 'End of the event')]));
                    }
                }],
            'description' => ['nullable', 'string', 'max:255'],
            'active' => ['required', 'boolean'],
        ];
    }
}
