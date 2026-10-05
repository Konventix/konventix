<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Illuminate\Support\Collection;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Catalogue\CatalogueAnnouncement;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Models\Game;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * The catalogue backfill (design §9.1): restates every game — or one
 * brand's — as `GameCatalogued`, or `GameRetired` for an inactive one, so a
 * read model built after the games were saved catches up. Idempotent for
 * every consumer that upserts on `gameId`. Dispatched by
 * `game-ops:announce-catalogue` as a system actor. A person may restate only
 * a brand of their own console scope, never "every brand" (a null brand is
 * refused by `AuthorizesBrandRows`).
 */
final class AnnounceCatalogue implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesBrandRows;

    public static function capability(): BackedEnum
    {
        return Permission::ManageCatalogue;
    }

    public function handle(?string $brandId = null): int
    {
        $announced = 0;

        Game::withoutBrandScope()
            ->when($brandId !== null, fn ($query) => $query->forBrand($brandId))
            ->orderBy('id')
            ->chunkById(200, function (Collection $games) use (&$announced): void {
                foreach ($games as $game) {
                    event(CatalogueAnnouncement::of($game));
                    $announced++;
                }
            });

        return $announced;
    }
}
