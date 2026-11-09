<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions\Concerns;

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
    private function putRule(string $brandId, string $scope, string $key, ?string $eventId, ?string $typeId, ?bool $label, ?array $fields): void
    {
        $rule = BadgeRule::withoutBrandScope()->where('brand_id', $brandId)->where('rule_key', $key)->first();

        if ($label === null && $fields === null) {
            $rule?->delete();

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
        ]);
        $rule->forceFill(['brand_id' => $brandId])->save();
    }
}
