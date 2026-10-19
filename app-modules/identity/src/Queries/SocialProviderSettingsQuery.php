<?php

declare(strict_types=1);

namespace Konventix\Identity\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Identity\Enums\Permission;
use Konventix\Identity\Models\SocialProviderSetting;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The sign-in provider settings rows (#533). The page and the nav entry
 * (Identity group > "Sign-in providers") ask this Query first, so a missing
 * capability refuses the read (ADR-0015); a write validates its Data before
 * the Action's capability check. Operator-only capability, one operator per
 * instance: no row narrowing.
 *
 * @implements Query<SocialProviderSetting>
 */
final class SocialProviderSettingsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageSocialProviders;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return SocialProviderSetting::query();
    }
}
