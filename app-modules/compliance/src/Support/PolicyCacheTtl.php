<?php

declare(strict_types=1);

namespace Konventix\Compliance\Support;

use Carbon\CarbonImmutable;
use Konventix\Compliance\Enums\PolicyVersionState;
use Konventix\Compliance\Models\Policy;
use Konventix\Compliance\Models\PolicyVersion;

/**
 * How long a cached legal-text resolution may live (spec principle 7): until
 * the next published version of any policy the brand reads becomes
 * effective. That moment is the one change no write announces; every write
 * bumps scope `policies` (`InvalidatePolicyCache`).
 */
final class PolicyCacheTtl
{
    public static function untilNextEffective(string $brandId, int $max = 600): int
    {
        $next = PolicyVersion::withoutBrandScope()
            ->whereIn('policy_id', Policy::withoutBrandScope()
                ->where(fn ($query) => $query->where('brand_id', $brandId)->orWhereNull('brand_id'))
                ->select('id'))
            ->where('state', PolicyVersionState::Published)
            ->where('effective_at', '>', now())
            ->min('effective_at');

        if ($next === null) {
            return $max;
        }

        return (int) max(1, min($max, ceil(CarbonImmutable::now()->diffInSeconds(CarbonImmutable::parse((string) $next)))));
    }
}
