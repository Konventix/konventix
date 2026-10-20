<?php

declare(strict_types=1);

namespace Konventix\Messaging\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Messaging\Enums\Permission;
use Konventix\Messaging\Models\BrandMailSettings;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Concerns\NarrowsToConsoleScope;

/**
 * The mail-settings rows of the brands of the console scope (the overview and
 * the edit page read through here). The brand list *is* the row
 * authorization (ADR-0015 "Reads"), fail-closed: an unresolved or guest
 * scope reads no row, a system actor reads every row (#560). Escapes
 * `BrandScope`: the admin host resolves no brand (ADR-0029).
 *
 * @implements Query<BrandMailSettings>
 */
final class MailSettingsQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ManageSenderIdentity;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $brandIds = $this->brandsToRead($actor, []);
        $rows = BrandMailSettings::withoutBrandScope();

        return $brandIds === null ? $rows : $rows->whereIn('brand_id', $brandIds);
    }
}
