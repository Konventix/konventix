<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Extensibility\Enums\Permission;
use Konventix\Extensibility\Events\ApiTokenRevoked;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizingAction;

final class RevokeApiToken implements AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageApiTokens;
    }

    public function handle(ApiToken $token): ApiToken
    {
        return DB::transaction(function () use ($token): ApiToken {
            /** @var ApiToken $locked */
            $locked = ApiToken::query()->whereKey($token->id)->lockForUpdate()->firstOrFail();

            if ($locked->revoked_at !== null) {
                return $locked;
            }

            $actor = app(ActorContext::class)->current();
            $locked->forceFill([
                'revoked_at' => now(),
                'revoked_by_user_id' => $actor?->type === ActorType::User ? $actor->id : null,
            ])->save();

            $event = new ApiTokenRevoked(tokenId: $locked->id, operatorId: $locked->operator_id, name: $locked->name);
            AfterCommit::dispatch($event);

            return $locked;
        });
    }
}
