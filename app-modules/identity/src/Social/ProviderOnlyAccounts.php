<?php

declare(strict_types=1);

namespace Konventix\Identity\Social;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Identity\Enums\AccountState;
use Konventix\Identity\Models\User;

/**
 * How many active accounts would lose their only way in if log-in with a
 * provider went off (#533 lock-out warning): no password, no passkey, linked
 * to this provider and to no other. Operator-wide — accounts are
 * (ADR-0016) — so console staff count too.
 */
final class ProviderOnlyAccounts
{
    public function count(string $provider): int
    {
        return User::query()
            ->where('state', AccountState::Active->value)
            ->where(static fn (Builder $query) => $query->whereNull('password')->orWhere('password', ''))
            ->whereDoesntHave('passkeys')
            ->whereHas('socialIdentities', static fn (Builder $query) => $query->where('provider', $provider))
            ->whereDoesntHave('socialIdentities', static fn (Builder $query) => $query->where('provider', '!=', $provider))
            ->count();
    }
}
