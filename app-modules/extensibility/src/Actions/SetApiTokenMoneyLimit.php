<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Extensibility\Enums\Permission;
use Konventix\Extensibility\Events\ApiTokenMoneyLimitChanged;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Platform\Authorization\ActingClient;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Sets what a token may move in money per 24 hours, in cents (#743).
 *
 * **A person does this, never a token.** `extensibility.manage-api-tokens` is
 * a capability a token's role could hold; `authorize()` refuses an actor of
 * type `api_token` whatever it holds, so a token can neither raise its own
 * limit nor another token's. A person acting through an AI client (MCP) is not
 * accepted either: the limit is a decision the person takes at the console.
 * There is no `/v1` or MCP route for this Action, and this check is the
 * second lock on that door.
 */
final class SetApiTokenMoneyLimit implements AuthorizesRows, AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageApiTokens;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $actor->type === ActorType::User && app(ActingClient::class)->context() === null;
    }

    public function handle(ApiToken $token, int $cents): ApiToken
    {
        return DB::transaction(function () use ($token, $cents): ApiToken {
            $locked = ApiToken::query()->whereKey($token->getKey())->lockForUpdate()->firstOrFail();
            $before = (int) $locked->money_limit_cents;

            if ($before === $cents) {
                return $locked;
            }

            $locked->forceFill(['money_limit_cents' => $cents])->save();

            AfterCommit::dispatch(new ApiTokenMoneyLimitChanged(
                tokenId: (string) $locked->getKey(),
                operatorId: $locked->operator_id,
                beforeCents: $before,
                afterCents: $cents,
            ));

            return $locked;
        });
    }
}
