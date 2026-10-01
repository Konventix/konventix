<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Konventix\Platform\Theming\ShapeCatalog;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One element group's shape (D-THM-02). Ranges are not form rules here:
 * `ThemeDocumentValidator` refuses out-of-range values for every path in
 * — the editor, an import file, the catalogue — with one set of messages.
 */
#[TypeScript]
final class ThemeShapeGroupData extends Data
{
    public function __construct(
        public int $radius,
        public int $borderWidth,
        public string $borderStyle,
        public string $shadow,
        public int $shadowX,
        public int $shadowY,
        public string $shadowColor,
    ) {}

    public static function defaultFor(string $group): self
    {
        return new self(...ShapeCatalog::defaults()[$group]);
    }
}
