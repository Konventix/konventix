<?php

declare(strict_types=1);

namespace Konventix\Compliance\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Compliance\Actions\Concerns\ChecksComplianceScope;
use Konventix\Compliance\Enums\Permission;
use Konventix\Compliance\Models\RetentionRule;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Edits a retention rule (step-5 R63). Both the rule as it is and the scope
 * it is moved to must be writable (R60): a brand user can neither change an
 * operator-wide rule nor turn their brand's rule into one.
 */
final class UpdateRetentionRule implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksComplianceScope;

    public static function capability(): BackedEnum
    {
        return Permission::ManageRetentionRules;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $rule = $arguments[0] ?? null;
        $attributes = $arguments[1] ?? [];
        $target = is_array($attributes) ? ($attributes['brand_id'] ?? null) : null;

        return $rule instanceof RetentionRule
            && $this->mayWriteRows($actor, $rule)
            && $this->mayWriteRow($actor, is_string($target) ? $target : null);
    }

    /** @param  array<string, mixed>  $attributes */
    public function handle(RetentionRule $rule, array $attributes): RetentionRule
    {
        return DB::transaction(function () use ($rule, $attributes): RetentionRule {
            $rule->forceFill($attributes)->save();
            AfterCommit::dispatch(CreateRetentionRule::recorded('compliance.retention-rule-updated', $rule));

            return $rule;
        });
    }
}
