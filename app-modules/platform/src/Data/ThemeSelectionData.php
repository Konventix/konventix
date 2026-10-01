<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The shared `themeSelection` prop and the head JSON (ADR-0074, D-THM-08):
 * identical for every visitor of a brand apart from `choice`, which only a
 * signed-in member has. The decision itself is the browser's —
 * `resources/js/lib/themePicker.js` — so the server never needs to know
 * which file a page finally wore.
 */
#[TypeScript]
final class ThemeSelectionData extends Data
{
    /**
     * @param  array<int, ThemeOptionData>  $options  The brand theme first, then the offered catalogue themes in the brand's order.
     */
    public function __construct(
        public string $brandId,
        public ?string $defaultThemeId,
        public int $generation,
        #[DataCollectionOf(ThemeOptionData::class)]
        public array $options,
        public ?ThemeChoiceData $choice,
    ) {}
}
