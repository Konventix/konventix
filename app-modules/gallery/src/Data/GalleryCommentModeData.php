<?php

declare(strict_types=1);

namespace Konventix\Gallery\Data;

use Konventix\Platform\Enums\CommentMode;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One comment mode the gallery editor offers, with the label the select shows.
 */
#[TypeScript]
final class GalleryCommentModeData extends Data
{
    public function __construct(
        public readonly string $value,
        public readonly string $label,
    ) {}

    /**
     * @return list<self>
     */
    public static function cases(): array
    {
        $modes = [];

        foreach (CommentMode::cases() as $mode) {
            $modes[] = new self($mode->value, $mode->label());
        }

        return $modes;
    }
}
