<?php

declare(strict_types=1);

namespace Konventix\Identity\Audience;

use Illuminate\Support\LazyCollection;
use Konventix\Identity\Enums\AccountState;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Messaging\Contracts\BrandAudience;

/**
 * Answers Messaging's `BrandAudience` from `brand_memberships` (#354):
 * every account with a membership of the brand whose state is `active`,
 * each once — the membership is unique per (user, brand). Stateless.
 *
 * It escapes `BrandScope` and filters by the brand it is asked about: the
 * caller is a queued listener with no request behind it, and may run on the
 * operator admin host, where the scope reads an empty table
 * (`.ai/rules/app-modules-src.md`). The state filter lives here because
 * Identity owns what "active" means — locked, anonymized and merged
 * accounts are nobody Messaging should reach. Placeholder addresses stay
 * in; Messaging decides what their mail channel can do.
 *
 * A cursor over plain rows, not models and not a list: a brand's audience is
 * the whole membership, and the listener chunks it. `activeMembersAmong()`
 * is the same question asked of one chunk of ids an event-based audience
 * produced (#102), answered as a list.
 */
final class MembershipBrandAudience implements BrandAudience
{
    /**
     * @return LazyCollection<int, string>
     */
    public function memberIdsOf(string $brandId): LazyCollection
    {
        return BrandMembership::withoutBrandScope()
            ->join('users', 'users.id', '=', 'brand_memberships.user_id')
            ->where('brand_memberships.brand_id', $brandId)
            ->where('users.state', AccountState::Active)
            ->orderBy('brand_memberships.user_id')
            ->select('brand_memberships.user_id')
            ->toBase()
            ->cursor()
            ->map(static fn (object $row): string => (string) $row->user_id);
    }

    /**
     * @param  list<string>  $userIds
     * @return list<string>
     */
    public function activeMembersAmong(string $brandId, array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        return array_values(BrandMembership::withoutBrandScope()
            ->join('users', 'users.id', '=', 'brand_memberships.user_id')
            ->where('brand_memberships.brand_id', $brandId)
            ->where('users.state', AccountState::Active)
            ->whereIn('brand_memberships.user_id', $userIds)
            ->orderBy('brand_memberships.user_id')
            ->select('brand_memberships.user_id')
            ->toBase()
            ->pluck('user_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }
}
