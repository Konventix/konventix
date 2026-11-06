<?php

declare(strict_types=1);

namespace Konventix\Compliance\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Compliance\Actions\Concerns\ChecksComplianceScope;
use Konventix\Compliance\Enums\Permission;
use Konventix\Compliance\Events\ComplianceActionRecorded;
use Konventix\Compliance\Models\RetentionRule;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * A retention rule from the console (step-5 R63). The attributes are the
 * controller's validated input (category, months, clock start, description,
 * active, `brand_id` — null for an operator-wide rule, which only an operator
 * user may create, R60).
 */
final class CreateRetentionRule implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksComplianceScope;

    public static function capability(): BackedEnum
    {
        return Permission::ManageRetentionRules;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $attributes = $arguments[0] ?? [];
        $brandId = is_array($attributes) ? ($attributes['brand_id'] ?? null) : null;

        return $this->mayWriteRow($actor, is_string($brandId) ? $brandId : null);
    }

    /** @param  array<string, mixed>  $attributes */
    public function handle(array $attributes): RetentionRule
    {
        return DB::transaction(function () use ($attributes): RetentionRule {
            $rule = RetentionRule::query()->create($attributes);
            AfterCommit::dispatch(self::recorded('compliance.retention-rule-created', $rule));

            return $rule;
        });
    }

    /** The audit event of a rule written: what the sweep will now do, never anything else (#740). */
    public static function recorded(string $action, RetentionRule $rule): ComplianceActionRecorded
    {
        return new ComplianceActionRecorded($action, (string) $rule->getKey(), $rule->brand_id, [
            'data_category' => $rule->data_category,
            'retention_months' => $rule->retention_months,
            'clock_start' => $rule->clock_start->value,
            'active' => $rule->active,
        ]);
    }
}
