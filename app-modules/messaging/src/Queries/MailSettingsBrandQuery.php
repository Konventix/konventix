<?php

declare(strict_types=1);

namespace Konventix\Messaging\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Messaging\Enums\Permission;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Concerns\NarrowsToConsoleScope;
use Konventix\Platform\Models\Brand;

/**
 * The brands whose mail settings the console edits: the console scope's
 * brands, fail-closed (an unresolved or guest scope reads none) — the finder
 * of the edit page and the save (#560, replacing `EnsuresBrandVisible`). A
 * brand without a settings row is still found here; `MailSettingsQuery`
 * reads the row. A brand out of reach is absent, so `firstOrFail()` answers
 * 404, and the capability is asked first, so a person without it gets 403.
 *
 * @implements Query<Brand>
 */
final class MailSettingsBrandQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ManageSenderIdentity;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $brandIds = $this->brandsToRead($actor, []);
        $brands = Brand::query();

        return $brandIds === null ? $brands : $brands->whereIn('id', $brandIds);
    }
}
