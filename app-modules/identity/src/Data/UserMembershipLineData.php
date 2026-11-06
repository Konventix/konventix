<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Konventix\Identity\Models\BrandMembership;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One brand an account is a member of, by name, and the day it was first seen
 * there.
 */
#[TypeScript]
final class UserMembershipLineData extends Data
{
    public function __construct(
        public readonly string $brand,
        public readonly string $firstSeenAt,
    ) {}

    /**
     * @param  iterable<BrandMembership>  $memberships
     * @param  array<string, string>  $brandNames  brand names by id
     * @return list<array<string, mixed>>
     */
    public static function ofMemberships(iterable $memberships, array $brandNames): array
    {
        $rows = [];

        foreach ($memberships as $membership) {
            $rows[] = (new self($brandNames[$membership->brand_id] ?? $membership->brand_id, $membership->first_seen_at->toDateString()))->toArray();
        }

        return $rows;
    }
}
