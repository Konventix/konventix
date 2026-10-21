<?php

declare(strict_types=1);

namespace Konventix\Platform\Blocks;

use Konventix\Platform\Enums\BlockEditorSurface;

/**
 * What a composition being edited belongs to, as
 * {@see ProvidesEditorContext::editorContext()} is told: the brand (null for
 * an operator-wide footer column) and where the composition lives.
 */
final readonly class BlockEditorTarget
{
    public function __construct(
        public ?string $brandId,
        public BlockEditorSurface $surface,
    ) {}
}
