<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Events\GameOpsActionRecorded;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Servers\StaticServerUsage;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Removes a catalogue server (spec B12), refused while a non-terminal
 * deployment holds it, naming the match. The server row is locked first, the
 * order `AttachManualServer` uses after its session lock, so a delete and an
 * attach cannot both win. Audited as `game-ops.server-deleted` (#751). Past deployments keep their rows; their
 * `static_server_id` is nulled by the foreign key.
 */
final class DeleteStaticServer implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use AuthorizesBrandRows;

    public static function capability(): BackedEnum
    {
        return Permission::ManageServers;
    }

    public function handle(StaticServer $server): void
    {
        DB::transaction(function () use ($server): void {
            /** @var StaticServer $row */
            $row = StaticServer::withoutBrandScope()->lockForUpdate()->findOrFail($server->getKey());
            $busy = StaticServerUsage::busyDeployment((string) $row->getKey());

            if ($busy !== null) {
                $holder = MatchSession::withoutBrandScope()->find($busy->match_session_id);

                throw ValidationException::withMessages([
                    'server' => __('This server is attached to :match and cannot be deleted.', [
                        'match' => $holder === null ? '—' : (StaticServerUsage::label($holder->sides) ?? '—'),
                    ]),
                ]);
            }

            $row->delete();
            AfterCommit::dispatch(new GameOpsActionRecorded('game-ops.server-deleted', (string) $row->getKey(), (string) $row->brand_id, ['name' => $row->name]));
        });
    }
}
