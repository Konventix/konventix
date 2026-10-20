<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions;

use BackedEnum;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Models\AdminFavorite;

/**
 * Persists a drag-reorder of the sidebar favourites (step-5 R52, ADR-0042):
 * the person's own list only. Ids they do not own are dropped rather than
 * fatal — a second tab may have unpinned one since the list was rendered.
 * Favourites missing from the payload keep their stored position.
 */
final class ReorderAdminFavorites implements AuthorizesRows, AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $user = $arguments[0] ?? null;

        return $actor->type === ActorType::System
            || ($actor->type === ActorType::User && $user instanceof Authenticatable && (string) $user->getAuthIdentifier() === $actor->id);
    }

    /** @param  list<string>  $ids */
    public function handle(Authenticatable $user, array $ids): void
    {
        $userId = (string) $user->getAuthIdentifier();

        $ownedIds = AdminFavorite::query()
            ->where('user_id', $userId)
            ->whereIn('id', $ids)
            ->pluck('id')
            ->all();

        $ordered = array_values(array_filter(
            $ids,
            fn (string $id): bool => in_array($id, $ownedIds, true),
        ));

        DB::transaction(function () use ($ordered, $userId): void {
            foreach ($ordered as $index => $id) {
                AdminFavorite::query()
                    ->where('user_id', $userId)
                    ->whereKey($id)
                    ->update(['position' => $index + 1]);
            }
        });
    }
}
