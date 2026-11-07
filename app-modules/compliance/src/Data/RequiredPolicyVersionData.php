<?php

declare(strict_types=1);

namespace Konventix\Compliance\Data;

use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Compliance\Support\PolicyMarkdown;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A text the consent gate asks the person to agree to, rendered.
 */
#[TypeScript]
final class RequiredPolicyVersionData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $slug,
        public readonly string $version,
        public readonly ?string $effectiveAt,
        public readonly string $html,
    ) {}

    /**
     * @param  iterable<PolicyVersion>  $versions
     * @return list<array<string, mixed>>
     */
    public static function ofVersions(iterable $versions, PolicyMarkdown $markdown): array
    {
        $rows = [];

        foreach ($versions as $version) {
            $rows[] = (new self(
                (string) $version->getKey(),
                $version->policy->name,
                $version->policy->slug,
                $version->version,
                $version->effective_at?->toIso8601String(),
                $markdown->toHtml($version->content),
            ))->toArray();
        }

        return $rows;
    }
}
