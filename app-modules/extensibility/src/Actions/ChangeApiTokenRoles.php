<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Extensibility\Actions\Concerns\GrantsOnlyHeldRoles;
use Konventix\Extensibility\Enums\Permission;
use Konventix\Extensibility\Events\ApiTokenRolesChanged;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Models\Role;

final class ChangeApiTokenRoles implements AuthorizesRows, AuthorizingAction
{
    use GrantsOnlyHeldRoles;

    public static function capability(): BackedEnum
    {
        return Permission::ManageApiTokens;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->onlyHeldRoles($actor, (string) $arguments[0]->operator_id, $arguments[1]);
    }

    /**
     * @param  list<string>  $roleIds
     */
    public function handle(ApiToken $token, array $roleIds): ApiToken
    {
        return DB::transaction(function () use ($token, $roleIds): ApiToken {
            $before = array_values($this->inOperatorTeam($token->operator_id, fn (): array => $token->roles()->pluck('id')->map(fn ($id): string => (string) $id)->all()));

            $this->inOperatorTeam($token->operator_id, fn () => $token->syncRoles(Role::query()->whereKey($roleIds)->get()));

            $event = new ApiTokenRolesChanged(
                tokenId: $token->id,
                operatorId: $token->operator_id,
                before: $before,
                after: $roleIds,
            );
            AfterCommit::dispatch($event);

            return $token;
        });
    }
}
