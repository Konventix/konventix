<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Events\GameOpsActionRecorded;
use Konventix\GameOps\Models\StaticServer;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Enables or disables a catalogue server (spec B12): a disabled one is no
 * longer offered at the desk. A match already running on it keeps its
 * deployment; nothing is released. Audited as `game-ops.server-enabled` /
 * `game-ops.server-disabled` (#751).
 */
final class ToggleStaticServer implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use AuthorizesBrandRows;

    public static function capability(): BackedEnum
    {
        return Permission::ManageServers;
    }

    public function handle(StaticServer $server, bool $enabled): StaticServer
    {
        return DB::transaction(function () use ($server, $enabled): StaticServer {
            /** @var StaticServer $row */
            $row = StaticServer::withoutBrandScope()->lockForUpdate()->findOrFail($server->getKey());
            $row->forceFill(['is_enabled' => $enabled])->save();

            AfterCommit::dispatch(new GameOpsActionRecorded($enabled ? 'game-ops.server-enabled' : 'game-ops.server-disabled', (string) $row->getKey(), (string) $row->brand_id, ['name' => $row->name]));

            return $row;
        });
    }
}
