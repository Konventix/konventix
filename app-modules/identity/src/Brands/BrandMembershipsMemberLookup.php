<?php

declare(strict_types=1);

namespace Konventix\Identity\Brands;

use Carbon\CarbonInterface;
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
 *
 * `$joinedBy` filters on `created_at`, which is the membership's write
 * time. `first_seen_at` is the one the Eventula import backdates to the
 * account's original registration (`contrib/eventula-migration/apply-users.php`),
 * so it cannot tell an imported membership from a later one.
 */
final class BrandMembershipsMemberLookup implements BrandMemberLookup
{
    public function memberBrandIds(string $userId, array $brandIds): array
    {
        // Every scope off, not just the brand hatch: on the admin host the hatch
        // narrows a brand-role moderator to their active brand, which would cut
        // "known to the moderator's operator" (#431) down to one brand. The
        // caller names the brands it means.
        return array_values(BrandMembership::withoutGlobalScopes()
            ->where('user_id', $userId)
            ->whereIn('brand_id', $brandIds)
            ->pluck('brand_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    public function userIdsOf(string $brandId, ?CarbonInterface $joinedBy = null): array
    {
        return array_values(BrandMembership::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->when($joinedBy !== null, fn ($query) => $query->where('created_at', '<=', $joinedBy))
            ->orderBy('user_id')
            ->pluck('user_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }
}
