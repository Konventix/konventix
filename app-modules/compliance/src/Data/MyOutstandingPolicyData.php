<?php

declare(strict_types=1);

namespace Konventix\Compliance\Data;

use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Platform\Data\Concerns\OfModels;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A text the person has yet to agree to, on their privacy page.
 */
#[TypeScript]
final class MyOutstandingPolicyData extends Data
{
    use OfModels;

    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $slug,
        public readonly string $version,
    ) {}

    public static function ofModel(PolicyVersion $version): self
    {
        return new self((string) $version->getKey(), $version->policy->name, $version->policy->slug, $version->version);
    }
}
