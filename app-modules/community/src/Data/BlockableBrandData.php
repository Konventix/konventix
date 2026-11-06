<?php

declare(strict_types=1);

namespace Konventix\Community\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A brand the moderator may block profiles on (#737): in the console scope with
 * Community on. Feeds the brand picker of the blocked-profiles page.
 */
#[TypeScript]
final class BlockableBrandData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
    ) {}
}
