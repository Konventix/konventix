<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Konventix\Platform\Theming\ShapeCatalog;
use Konventix\Platform\Theming\TokenCatalog;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The theme editor's read-only reference data: the overridable token catalog
 * plus the contrast pairs it must satisfy (ADR-0008). Never hand-built with
 * an inline `->map(fn ...)` in the controller (ADR-0009) — ThemeAdminController
 * calls fromCatalog(), which is the single place TokenCatalog's plain arrays
 * become a typed, TypeScript-generated shape.
 */
#[TypeScript]
final class ThemeCatalogData extends Data
{
    /**
     * @param  array<int, ThemeTokenGroupData>  $groups
     * @param  array<int, ThemeContrastPairData>  $contrastPairs
     * @param  array<int, string>  $borderStyles
     * @param  array<int, string>  $shadows
     */
    public function __construct(
        #[DataCollectionOf(ThemeTokenGroupData::class)]
        public array $groups,
        #[DataCollectionOf(ThemeContrastPairData::class)]
        public array $contrastPairs,
        public ThemeShapeData $shapeDefaults,
        public int $maxRadius,
        public int $maxBorderWidth,
        public int $maxShadowOffset,
        public array $borderStyles,
        public array $shadows,
    ) {}

    public static function fromCatalog(): self
    {
        return new self(
            groups: array_map(
                static fn (array $group): ThemeTokenGroupData => new ThemeTokenGroupData(
                    key: $group['key'],
                    label: __($group['label']),
                    tokens: array_map(
                        static fn (array $token): ThemeTokenDefinitionData => new ThemeTokenDefinitionData(...[...$token, 'label' => __($token['label'])]),
                        $group['tokens'],
                    ),
                ),
                TokenCatalog::groups(),
            ),
            contrastPairs: array_map(
                static fn (array $pair): ThemeContrastPairData => new ThemeContrastPairData(...$pair),
                TokenCatalog::contrastPairs(),
            ),
            shapeDefaults: ThemeShapeData::defaults(),
            maxRadius: ShapeCatalog::MAX_RADIUS,
            maxBorderWidth: ShapeCatalog::MAX_BORDER_WIDTH,
            maxShadowOffset: ShapeCatalog::MAX_SHADOW_OFFSET,
            borderStyles: ShapeCatalog::BORDER_STYLES,
            shadows: ShapeCatalog::SHADOWS,
        );
    }
}
