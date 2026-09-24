<?php

declare(strict_types=1);

namespace Konventix\Platform\Brands;

/**
 * Who holds a membership of a brand, for work that carries ids, not models
 * (#350). Platform never imports Identity's BrandMembership (ADR-0004), so
 * Identity binds this in its provider; the answer is every account ULID
 * holding a membership of the brand, ordered by user id, whatever brand the
 * caller's context currently resolves.
 *
 * Bound as a plain class: an implementation must capture no scoped binding
 * (`.ai/rules/providers.md`).
 */
interface BrandMemberLookup
{
    /**
     * @return list<string>
     */
    public function userIdsOf(string $brandId): array;
}
