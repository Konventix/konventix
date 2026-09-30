<?php

declare(strict_types=1);

namespace Konventix\Admission\Support;

use Illuminate\Support\Facades\Gate;
use Konventix\Admission\Enums\Permission;

/**
 * The tabs of the console's Einlass page and the capability each one needs
 * (entrance PWA design §4). Order is display order and redirect order: the
 * page opens on the first tab the user may see. A tab exists here only once
 * its page does — a later slice adds its slug (`check-in` first, `door-checks`
 * after `checkpoints`, `log` last) together with its route and page.
 *
 * The slug is also the route-name suffix: `admin.events.entrance.<slug>`.
 */
final class EntranceTabs
{
    /** @var array<string, Permission> */
    private const array TABS = [
        'check-in' => Permission::CheckInAttendees,
        'devices' => Permission::ManageCheckpoints,
        'checkpoints' => Permission::ManageCheckpoints,
        'door-checks' => Permission::ManageCheckpoints,
        'log' => Permission::ViewCheckInLog,
    ];

    /**
     * The slugs the signed-in user may open, in display order.
     *
     * @return list<string>
     */
    public static function visible(): array
    {
        $visible = [];

        foreach (self::TABS as $slug => $permission) {
            if (Gate::allows($permission->value)) {
                $visible[] = $slug;
            }
        }

        return $visible;
    }
}
