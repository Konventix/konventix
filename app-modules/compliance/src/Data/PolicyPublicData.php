<?php

declare(strict_types=1);

namespace Konventix\Compliance\Data;

use Konventix\Compliance\Models\Policy;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Compliance\Support\PolicyMarkdown;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The text a visitor reads at its public address. `scope` says which of the
 * two texts this is: "published by the operator" is a different statement
 * from "published by this brand". `effectiveAt` is an instant with its
 * offset, not a calendar day: a version dated 00:30 in Berlin is 22:30Z the
 * day before (B5).
 */
#[TypeScript]
final class PolicyPublicData extends Data
{
    public function __construct(
        public readonly string $name,
        public readonly string $slug,
        public readonly string $scope,
        public readonly string $version,
        public readonly ?string $effectiveAt,
        public readonly bool $requiresConsent,
        public readonly string $html,
    ) {}

    public static function ofVersion(Policy $policy, PolicyVersion $version, PolicyMarkdown $markdown): self
    {
        return new self(
            $policy->name,
            $policy->slug,
            $policy->isOperatorWide() ? 'operator' : 'brand',
            $version->version,
            $version->effective_at?->toIso8601String(),
            $version->requires_consent,
            $markdown->toHtml($version->content),
        );
    }
}
