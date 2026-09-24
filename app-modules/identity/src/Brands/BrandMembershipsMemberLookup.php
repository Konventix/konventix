<?php

declare(strict_types=1);

namespace Konventix\Identity\Brands;

use Konventix\Identity\Models\BrandMembership;
use Konventix\Platform\Brands\BrandMemberLookup;

/**
 * Answers Platform's `BrandMemberLookup` from `brand_memberships`
 * (ADR-0004, #350). Stateless.
 *
 * It escapes `BrandScope` and filters by the brand it is asked about: the
 * caller may be a console command whose ambient brand is another one, or
 * none at all, where the scope would read an empty table
 * (`.ai/rules/app-modules-src.md`).
 */
final class BrandMembershipsMemberLookup implements BrandMemberLookup
{
    public function userIdsOf(string $brandId): array
    {
        return array_values(BrandMembership::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->orderBy('user_id')
            ->pluck('user_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }
}
