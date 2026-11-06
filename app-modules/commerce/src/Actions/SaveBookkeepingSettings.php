<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Konventix\Commerce\Actions\Concerns\ChecksConsoleOperator;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Events\CommerceActionRecorded;
use Konventix\Commerce\Models\BookkeepingSettings;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Saves the operator's DATEV account mapping (ADR-0040). One row per
 * operator — the operator is the taxpayer (D-COM-05) — so this updates the
 * existing row or creates it. The caller validates `$attributes` (the
 * console form's rules); the keys are the table's columns.
 */
final class SaveBookkeepingSettings implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleOperator;

    public static function capability(): BackedEnum
    {
        return Permission::ExportBookkeeping;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnOperator($actor, (string) ($arguments[0] ?? $arguments['operatorId'] ?? ''));
    }

    /**
     * @param  array<string, int|string|null>  $attributes
     */
    public function handle(string $operatorId, array $attributes): BookkeepingSettings
    {
        $settings = BookkeepingSettings::query()->updateOrCreate(
            ['operator_id' => $operatorId],
            $attributes,
        );
        // Account numbers of the chart of accounts only, no bank detail: the entry says that the settings changed.
        CommerceActionRecorded::dispatch('commerce.bookkeeping.settings-saved', $operatorId, null);

        return $settings;
    }
}
