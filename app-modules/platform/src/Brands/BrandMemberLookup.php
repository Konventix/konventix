<?php

declare(strict_types=1);

namespace Konventix\Platform\Brands;

use Carbon\CarbonInterface;

/**
 * Who holds a membership of a brand, for work that carries ids, not models
 * (#350). Platform never imports Identity's BrandMembership (ADR-0004), so
 * Identity binds this in its provider; the answer is every account ULID
 * holding a membership of the brand, ordered by user id, whatever brand the
 * caller's context currently resolves.
 *
 * `$joinedBy` narrows the answer to memberships written at or before that
 * moment — the membership's own write time, not the backdated
 * `first_seen_at` a migration may carry — so a caller can name exactly the
 * accounts one import wrote and leave everyone who joined later alone.
 *
 * Bound as a plain class: an implementation must capture no scoped binding
 * (`.ai/rules/providers.md`).
 */
interface BrandMemberLookup
{
    /**
     * @return list<string>
     */
    public function userIdsOf(string $brandId, ?CarbonInterface $joinedBy = null): array;

    /**
     * Which of `$brandIds` the account holds a membership of — the one source
     * for "is this person known to that operator" (#431).
     *
     * @param  array<int, string>  $brandIds
     * @return list<string>
     */
    public function memberBrandIds(string $userId, array $brandIds): array;
}
