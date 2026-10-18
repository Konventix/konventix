<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Extensibility\Enums\Permission;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The API tokens of the operator (argument `[0]`: the operator ULID, the
 * console scope's `operatorId()`). Tokens belong to the operator, not to a
 * brand (ADR-0073), so the operator id *is* the row narrowing. Also the token
 * console's capability check and its nav entry's Query.
 *
 * @implements Query<ApiToken>
 */
final class ApiTokensQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageApiTokens;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return ApiToken::query()->where('operator_id', (string) ($arguments[0] ?? ''));
    }
}
