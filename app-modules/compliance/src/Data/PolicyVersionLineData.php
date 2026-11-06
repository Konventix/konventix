<?php

declare(strict_types=1);

namespace Konventix\Compliance\Data;

use Illuminate\Support\Collection;
use Konventix\Compliance\Enums\PolicyVersionState;
use Konventix\Compliance\Models\PolicyVersion;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One version of a text in the editor's version list, with how many people
 * hold a live agreement to it. A published or retired version is frozen
 * (`editable` false), and so is any version of an inherited text.
 */
#[TypeScript]
final class PolicyVersionLineData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $version,
        public readonly PolicyVersionState $state,
        public readonly bool $requiresConsent,
        public readonly ?string $effectiveAt,
        public readonly ?string $publishedAt,
        public readonly int $consents,
        public readonly bool $editable,
    ) {}

    /**
     * @param  iterable<PolicyVersion>  $versions
     * @param  Collection<string, int>  $consents  agreements per version id
     * @return list<array<string, mixed>>
     */
    public static function ofVersions(iterable $versions, Collection $consents, bool $inherited): array
    {
        $rows = [];

        foreach ($versions as $version) {
            $rows[] = (new self(
                (string) $version->getKey(),
                $version->version,
                $version->state,
                $version->requires_consent,
                $version->effective_at?->toIso8601String(),
                $version->published_at?->toIso8601String(),
                (int) ($consents[$version->getKey()] ?? 0),
                ! $inherited && $version->state === PolicyVersionState::Draft,
            ))->toArray();
        }

        return $rows;
    }
}
