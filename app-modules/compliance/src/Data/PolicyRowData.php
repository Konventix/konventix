<?php

declare(strict_types=1);

namespace Konventix\Compliance\Data;

use Illuminate\Support\Collection;
use Konventix\Compliance\Enums\PolicyVersionState;
use Konventix\Compliance\Models\Policy;
use Konventix\Compliance\Models\PolicyVersion;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One text on the console's policy list. `scope` says whether the row is the
 * operator's own text, inherited by every brand that has not published its
 * own (GitLab #76); `bound` is ADR-0066 D-CPL-04: only the exception, a text
 * bound to something, is marked. `effectiveAt` is an instant with its offset.
 */
#[TypeScript]
final class PolicyRowData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $slug,
        public readonly string $scope,
        public readonly bool $inherited,
        public readonly string $brandName,
        public readonly int $shadowedByBrands,
        public readonly bool $shadowsOperator,
        public readonly bool $bound,
        public readonly int $versions,
        public readonly ?string $publishedVersion,
        public readonly bool $requiresConsent,
        public readonly ?string $effectiveAt,
    ) {}

    /**
     * @param  Collection<int, PolicyVersion>  $own  the policy's versions
     * @param  array<string, string>  $brandNames  brand names by id
     * @param  array{brandCounts: array<string, int>, operatorSlugs: list<string>}  $shadows
     * @param  list<string>  $boundPolicyIds
     */
    public static function ofPolicy(Policy $policy, Collection $own, bool $allBrandsAllowed, array $brandNames, array $shadows, array $boundPolicyIds): self
    {
        $published = $own->firstWhere('state', PolicyVersionState::Published);
        $operatorWide = $policy->isOperatorWide();

        return new self(
            (string) $policy->getKey(),
            $policy->name,
            $policy->slug,
            $operatorWide ? 'operator' : 'brand',
            $operatorWide && ! $allBrandsAllowed,
            $operatorWide ? __('Operator-wide') : ($brandNames[$policy->brand_id] ?? '—'),
            $operatorWide ? ($shadows['brandCounts'][$policy->slug] ?? 0) : 0,
            ! $operatorWide && in_array($policy->slug, $shadows['operatorSlugs'], true),
            in_array((string) $policy->getKey(), $boundPolicyIds, true),
            $own->count(),
            $published?->version,
            (bool) $published?->requires_consent,
            $published?->effective_at?->toIso8601String(),
        );
    }
}
