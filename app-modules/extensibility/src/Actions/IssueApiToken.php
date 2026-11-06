<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Extensibility\Actions\Concerns\GrantsOnlyHeldRoles;
use Konventix\Extensibility\Data\IssueApiTokenData;
use Konventix\Extensibility\Data\IssuedApiToken;
use Konventix\Extensibility\Enums\Permission;
use Konventix\Extensibility\Events\ApiTokenIssued;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Platform\Authorization\ActingClient;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Models\Role;

/**
 * ADR-0073 point 3: 30 days unless the issuer chooses another date or none.
 */
final class IssueApiToken implements AuthorizesRows, AuthorizingAction
{
    use GrantsOnlyHeldRoles;

    public static function capability(): BackedEnum
    {
        return Permission::ManageApiTokens;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        // #743: a limit above 0 is a person's decision, as in `SetApiTokenMoneyLimit`.
        if ($arguments[1]->moneyLimitCents() > 0 && ! ($actor->type === ActorType::User && app(ActingClient::class)->context() === null)) {
            return false;
        }

        return $this->onlyHeldRoles($actor, (string) $arguments[0], $arguments[1]->roleIds);
    }

    public function handle(string $operatorId, IssueApiTokenData $data): IssuedApiToken
    {
        return DB::transaction(function () use ($operatorId, $data): IssuedApiToken {
            // Revoked tokens free their name: only live ones must stay tellable apart.
            if (ApiToken::query()->where('operator_id', $operatorId)->whereNull('revoked_at')->where('name', $data->name)->exists()) {
                throw ValidationException::withMessages(['name' => 'A token with this name already exists.']);
            }

            $actor = app(ActorContext::class)->current();
            $secret = ApiToken::newSecret();

            $token = new ApiToken([
                'operator_id' => $operatorId,
                'name' => $data->name,
                'issued_by_user_id' => $actor?->type === ActorType::User ? $actor->id : $actor?->onBehalfOfUserId(),
                'expires_at' => $data->neverExpires ? null : ($data->expiresAt ?? now()->addDays(30)),
            ]);
            $token->forceFill(['token_hash' => ApiToken::hashSecret($secret), 'money_limit_cents' => $data->moneyLimitCents()])->save();

            $this->inOperatorTeam($operatorId, fn () => $token->syncRoles(Role::query()->whereKey($data->roleIds)->get()));

            $event = new ApiTokenIssued(
                tokenId: $token->id,
                operatorId: $operatorId,
                name: $token->name,
                roleIds: $data->roleIds,
                expiresAt: $token->expires_at?->toIso8601String(),
                moneyLimitCents: $data->moneyLimitCents(),
            );
            AfterCommit::dispatch($event);

            return new IssuedApiToken($token, $secret);
        });
    }
}
