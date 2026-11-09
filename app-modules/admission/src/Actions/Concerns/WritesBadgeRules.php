<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions\Concerns;

use Konventix\Admission\Data\A6RuleData;
use Konventix\Admission\Models\BadgeRule;

/**
 * One rule level, written or removed: a level that inherits everything has no
 * row (#759). The row is found by its key under a lock-free upsert shape; the
 * unique `(brand_id, rule_key)` keeps two writers from making two.
 */
trait WritesBadgeRules
{
    /**
     * @param  array<string, array{mode: string, default: bool}>|null  $fields
     */
    private function putRule(string $brandId, string $scope, string $key, ?string $eventId, ?string $typeId, ?bool $label, ?array $fields, ?A6RuleData $a6 = null): void
    {
        $rule = BadgeRule::withoutBrandScope()->where('brand_id', $brandId)->where('rule_key', $key)->first();
        $a6 ??= new A6RuleData;

        // The uploaded A6 PDF lives on the same row and is not this form's to
        // change: a row that holds one is kept even when every answer inherits.
        if ($label === null && $fields === null && $a6->isEmpty()) {
            if ($rule !== null && $rule->a6_media_id === null) {
                $rule->delete();
            } elseif ($rule !== null) {
                $rule->fill(['label_enabled' => null, 'fields' => null, 'a6_enabled' => null, 'a6_routes' => null])->save();
            }

            return;
        }

        $rule ??= new BadgeRule;
        $rule->fill([
            'rule_key' => $key,
            'scope' => $scope,
            'event_id' => $eventId,
            'registration_type_id' => $typeId,
            'label_enabled' => $label,
            'fields' => $fields,
            'a6_enabled' => $a6->enabled,
            'a6_routes' => $a6->cleanRoutes(),
        ]);
        $rule->forceFill(['brand_id' => $brandId])->save();
    }
}
