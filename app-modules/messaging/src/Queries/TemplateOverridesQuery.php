<?php

declare(strict_types=1);

namespace Konventix\Messaging\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Messaging\Enums\Permission;
use Konventix\Messaging\Models\TemplateOverride;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * The per-brand template overrides of the brands of the console scope (the
 * editor's index marks which keys a brand rewrote, the edit page loads the
 * rows of one key). The code catalogue — which templates exist — is not a
 * table and stays in `TemplateRegistry`. Escapes `BrandScope` (ADR-0029); the
 * caller adds `brand_id` and `template_key`, so a brand outside the scope reads
 * nothing.
 *
 * @implements Query<TemplateOverride>
 */
final class TemplateOverridesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageMessageTemplates;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return TemplateOverride::withoutBrandScope()
            ->whereIn('brand_id', app(ConsoleScope::class)->brandIds());
    }
}
