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
 * The text the policy editor opens on: the policy's name and slug with its
 * scope (`operator` when every brand inherits it, GitLab #76), whether a brand
 * user may only read it (#370), the name of the scope it belongs to, and
 * whether a published version froze the slug.
 */
#[TypeScript]
final class PolicyEditData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $scope,
        public readonly bool $inherited,
        public readonly string $brandName,
        public readonly bool $slugFrozen,
        public readonly string $name,
        public readonly string $slug,
    ) {}

    /**
     * @param  Collection<int, PolicyVersion>  $versions
     * @param  array<string, string>  $brandNames  brand names by id
     */
    public static function ofPolicy(Policy $policy, Collection $versions, bool $inherited, array $brandNames): self
    {
        return new self(
            (string) $policy->getKey(),
            $policy->isOperatorWide() ? 'operator' : 'brand',
            $inherited,
            $policy->isOperatorWide() ? __('Operator-wide') : ($brandNames[$policy->brand_id] ?? '—'),
            $versions->contains(fn (PolicyVersion $version): bool => $version->state !== PolicyVersionState::Draft),
            $policy->name,
            $policy->slug,
        );
    }
}
