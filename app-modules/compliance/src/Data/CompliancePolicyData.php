<?php

declare(strict_types=1);

namespace Konventix\Compliance\Data;

use Konventix\Compliance\Models\Policy;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * A policy as the token API answers it (#740): the list carries the published
 * text's label and date, a single policy also its versions (without their
 * text) and where it applies. `brand` is the brand's slug, null for the
 * operator's own text.
 */
final class CompliancePolicyData extends Data
{
    /**
     * @param  list<CompliancePolicyVersionData>|null  $versions  newest first; only in a single policy's answer
     * @param  list<CompliancePolicyBindingData>|null  $bindings  only in a single policy's answer
     */
    public function __construct(
        public readonly string $id,
        public readonly string $slug,
        public readonly string $name,
        public readonly ?string $brand,
        public readonly ?string $publishedVersion,
        public readonly ?string $effectiveAt,
        #[DataCollectionOf(CompliancePolicyVersionData::class)]
        public readonly ?array $versions = null,
        #[DataCollectionOf(CompliancePolicyBindingData::class)]
        public readonly ?array $bindings = null,
    ) {}

    /**
     * @param  list<CompliancePolicyVersionData>|null  $versions
     * @param  list<CompliancePolicyBindingData>|null  $bindings
     */
    public static function ofModel(Policy $policy, ?string $brandSlug, ?CompliancePolicyVersionData $published, ?array $versions = null, ?array $bindings = null): self
    {
        return new self(
            id: (string) $policy->getKey(),
            slug: $policy->slug,
            name: $policy->name,
            brand: $brandSlug,
            publishedVersion: $published?->version,
            effectiveAt: $published?->effectiveAt,
            versions: $versions,
            bindings: $bindings,
        );
    }
}
