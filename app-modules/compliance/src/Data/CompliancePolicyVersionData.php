<?php

declare(strict_types=1);

namespace Konventix\Compliance\Data;

use Konventix\Compliance\Models\PolicyVersion;
use Spatie\LaravelData\Data;

/**
 * A policy version as the token API answers it (#740). The Markdown text is
 * only in a single version's answer (`withContent`), never in a list, so a
 * policy with many long versions stays cheap to read.
 */
final class CompliancePolicyVersionData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $policyId,
        public readonly string $version,
        public readonly string $state,
        public readonly bool $requiresConsent,
        public readonly string $lawfulBasis,
        public readonly ?string $effectiveAt,
        public readonly ?string $publishedAt,
        public readonly ?string $contentMarkdown = null,
    ) {}

    public static function ofModel(PolicyVersion $version, bool $withContent = false): self
    {
        return new self(
            id: (string) $version->getKey(),
            policyId: (string) $version->policy_id,
            version: $version->version,
            state: $version->state->value,
            requiresConsent: $version->requires_consent,
            lawfulBasis: $version->lawful_basis->value,
            effectiveAt: $version->effective_at?->toIso8601String(),
            publishedAt: $version->published_at?->toIso8601String(),
            contentMarkdown: $withContent ? $version->content : null,
        );
    }
}
