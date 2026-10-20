<?php

declare(strict_types=1);

namespace Konventix\Compliance\Support;

use Konventix\Compliance\Models\Policy;

/**
 * Which policy a brand reads under a slug, from `BrandPolicies`' cached rows
 * (no query): the brand's own, else the operator's. The public policy page
 * asks it before reading the version through its Query (step-5 Task 5
 * ruling 2).
 */
final class PolicyLookup
{
    public function resolveFor(string $brandId, string $slug): ?Policy
    {
        return Policy::resolveFor($brandId, $slug);
    }
}
