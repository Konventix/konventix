<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use InvalidArgumentException;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The shape half of a v3 theme: controls (buttons, inputs, badges),
 * surfaces (cards, panels) and overlays (dialogs, menus, tooltips).
 */
#[TypeScript]
final class ThemeShapeData extends Data
{
    public function __construct(
        public ThemeShapeGroupData $controls,
        public ThemeShapeGroupData $surfaces,
        public ThemeShapeGroupData $overlays,
    ) {}

    public static function defaults(): self
    {
        return new self(
            controls: ThemeShapeGroupData::defaultFor('controls'),
            surfaces: ThemeShapeGroupData::defaultFor('surfaces'),
            overlays: ThemeShapeGroupData::defaultFor('overlays'),
        );
    }

    public function group(string $name): ThemeShapeGroupData
    {
        return match ($name) {
            'controls' => $this->controls,
            'surfaces' => $this->surfaces,
            'overlays' => $this->overlays,
            default => throw new InvalidArgumentException("Unknown shape group [{$name}]."),
        };
    }
}
