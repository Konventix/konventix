<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Data\Blocks;

use Konventix\Sponsoring\Data\PublicSponsorData;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Server-resolved props of `sponsoring/blocks/SponsorHeroBlock`. `found` is
 * false when the stored sponsor is inactive, unknown or another brand's —
 * the block then renders nothing (event sponsors design §5). `textHtml` is
 * the block's own text or, when it has none, the sponsor's description,
 * rendered by `SponsorMarkdown` (raw HTML stripped).
 */
#[TypeScript]
final class SponsorHeroResolvedData extends Data
{
    public function __construct(
        public readonly bool $found,
        public readonly ?string $headline,
        public readonly ?string $textHtml,
        public readonly ?PublicSponsorData $sponsor,
    ) {}

    public static function hidden(): self
    {
        return new self(found: false, headline: null, textHtml: null, sponsor: null);
    }
}
