<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Platform\Data\SponsorDisplayData;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One prize as the public surfaces show it (competition sponsors and prizes
 * design §5): placement badge, prize text, description, picture URL (null
 * when none or no longer served) and the sponsor — null when the prize
 * names none or Sponsoring does not show it (D-CSP-05).
 */
#[TypeScript]
final class PrizeData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $placement,
        public readonly string $prize,
        public readonly ?string $description,
        public readonly ?string $imageUrl,
        public readonly ?SponsorDisplayData $sponsor,
    ) {}
}
