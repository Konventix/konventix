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
use Konventix\Platform\Data\AdminFavoriteData;
use Konventix\Platform\Models\AdminFavorite;

/**
 * Pins a console page to the person's favourites (step-5 R52): their own
 * list only. Pinning the same URL twice keeps one row.
 */
final class AddAdminFavorite implements AuthorizesRows, AuthorizingAction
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

    public function handle(Authenticatable $user, AdminFavoriteData $data): AdminFavorite
    {
        return DB::transaction(function () use ($user, $data): AdminFavorite {
            $userId = (string) $user->getAuthIdentifier();

            return AdminFavorite::query()->firstOrCreate(
                ['user_id' => $userId, 'url' => $data->url],
                [
                    'label' => $data->label,
                    // A new pin lands at the end of the user's order (ADR-0042);
                    // reordering is an explicit drag, never a side effect of
                    // pinning.
                    'position' => (int) AdminFavorite::query()
                        ->where('user_id', $userId)
                        ->max('position') + 1,
                ],
            );
        });
    }
}
