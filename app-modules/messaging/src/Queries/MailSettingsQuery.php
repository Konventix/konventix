<?php

declare(strict_types=1);

namespace Konventix\Messaging\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Messaging\Enums\Permission;
use Konventix\Messaging\Models\BrandMailSettings;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * The mail-settings rows of the brands of the console scope (the overview and
 * the edit page read through here). The brand list *is* the row
 * authorization (ADR-0015 "Reads"): without a resolved scope the list is
 * empty. Escapes `BrandScope`: the admin host resolves no brand (ADR-0029).
 * The overview used to load every row and filter in PHP.
 *
 * @implements Query<BrandMailSettings>
 */
final class MailSettingsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageSenderIdentity;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return BrandMailSettings::withoutBrandScope()
            ->whereIn('brand_id', app(ConsoleScope::class)->brandIds());
    }
}
