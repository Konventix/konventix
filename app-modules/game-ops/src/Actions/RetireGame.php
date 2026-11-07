<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Catalogue\CatalogueAnnouncement;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Events\GameOpsActionRecorded;
use Konventix\GameOps\Models\Game;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Takes a game out of the picker (design §5.3). Nothing is deleted: a
 * discipline that already points at the game keeps the reference, and a
 * later save with "active" ticked brings it back. Audited as
 * `game-ops.game-retired` (#686).
 */
final class RetireGame implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use AuthorizesBrandRows;

    public static function capability(): BackedEnum
    {
        return Permission::ManageCatalogue;
    }

    public function handle(Game $game): void
    {
        DB::transaction(function () use ($game): void {
            $game->forceFill(['is_active' => false])->save();

            AfterCommit::dispatch(CatalogueAnnouncement::of($game));
            AfterCommit::dispatch(new GameOpsActionRecorded('game-ops.game-retired', (string) $game->getKey(), $game->brand_id, ['name' => $game->name, 'slug' => $game->slug]));
        });
    }
}
