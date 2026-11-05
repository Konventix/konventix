<?php

declare(strict_types=1);

namespace Konventix\Identity\Accounts;

use Illuminate\Contracts\Auth\Authenticatable;
use Konventix\Identity\Enums\AccountState;
use Konventix\Identity\Models\User;
use Konventix\Platform\Accounts\OpenAccountLookup;

/**
 * Identity's answer to Platform's `OpenAccountLookup`: the same three closed
 * states `EnsureAccountIsActive` ends a session for.
 */
final class EloquentOpenAccountLookup implements OpenAccountLookup
{
    public function find(string $userId): ?Authenticatable
    {
        $user = User::query()->find($userId);

        return $user === null || in_array($user->state, [AccountState::Locked, AccountState::Anonymized, AccountState::Merged], true) ? null : $user;
    }
}
