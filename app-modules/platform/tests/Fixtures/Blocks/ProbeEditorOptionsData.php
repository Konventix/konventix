<?php

declare(strict_types=1);

namespace Konventix\Platform\Tests\Fixtures\Blocks;

use Spatie\LaravelData\Data;

/** What {@see ProbeEditorBlock} hands its editor: what it was told and what it saw. */
final class ProbeEditorOptionsData extends Data
{
    public function __construct(
        public readonly ?string $targetBrandId,
        public readonly string $surface,
        public readonly ?string $brandInContext,
    ) {}
}
