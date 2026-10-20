<?php

declare(strict_types=1);

namespace Konventix\Compliance\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Compliance\Actions\Concerns\ChecksComplianceScope;
use Konventix\Compliance\Enums\Permission;
use Konventix\Compliance\Models\RetentionRule;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * A retention rule from the console (step-5 R63). The attributes are the
 * controller's validated input (category, months, clock start, description,
 * active, `brand_id` — null for an operator-wide rule, which only an operator
 * user may create, R60).
 */
final class CreateRetentionRule implements AuthorizesRows, AuthorizingAction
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
        return DB::transaction(fn (): RetentionRule => RetentionRule::query()->create($attributes));
    }
}
