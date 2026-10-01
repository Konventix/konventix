<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions;

use BackedEnum;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Artisan;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Exceptions\CommandFailedException;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Role;

/**
 * Runs `permissions:sync` (it has no brand option: capabilities and every
 * brand's untouched default roles are brought up to date) and returns the
 * roles of exactly the requested brand.
 */
final class SyncBrandRoles implements AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageRoles;
    }

    /**
     * @return Collection<int, Role>
     */
    public function handle(Brand $brand): Collection
    {
        $exit = Artisan::call('permissions:sync', ['--no-interaction' => true]);

        if ($exit !== 0) {
            throw CommandFailedException::roleSync($exit, Artisan::output());
        }

        return Role::query()->where('brand_id', $brand->getKey())->orderBy('name')->get(['id', 'name', 'default_key']);
    }
}
