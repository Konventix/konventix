<?php

declare(strict_types=1);

namespace Konventix\Messaging\Actions;

use BackedEnum;
use Konventix\Messaging\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Messaging\Enums\Permission;
use Konventix\Messaging\Models\TemplateOverride;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Models\Brand;

/**
 * Deletes a brand's override for one template key and locale (Task 8,
 * ADR-0048 decision 4) — `TemplateRenderer` falls back to the
 * module-registered default the moment the row is gone. Deleting a row that
 * does not exist is a no-op, not an error: "already at the default" is not
 * a failure.
 */
final class ResetTemplateOverride implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::ManageMessageTemplates;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    public function handle(Brand $brand, string $key, string $locale): void
    {
        TemplateOverride::withoutBrandScope()
            ->where('brand_id', $brand->getKey())
            ->where('template_key', $key)
            ->where('locale', $locale)
            ->delete();
    }
}
