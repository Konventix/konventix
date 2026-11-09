<?php

declare(strict_types=1);

namespace Konventix\GameOps\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Models\MinecraftChatLine;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The console copy of a Minecraft server's chat (#760): first argument the
 * list of brand ULIDs the caller may see (the row authorization, ADR-0015
 * "Reads"), second the server's ULID, optionally a line's ULID. Behind
 * `manage-servers`. Newest first here; the view reverses a page.
 *
 * @implements Query<MinecraftChatLine>
 */
final class MinecraftChatLinesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageServers;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];

        return MinecraftChatLine::withoutBrandScope()
            ->whereIn('brand_id', $brandIds)
            ->where('static_server_id', (string) ($arguments[1] ?? ''))
            ->when(isset($arguments[2]), fn (Builder $query) => $query->whereKey((string) $arguments[2]))
            ->orderByDesc('said_at')
            ->orderByDesc('id');
    }
}
