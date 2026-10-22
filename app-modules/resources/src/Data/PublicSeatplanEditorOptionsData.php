<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the `public-seatplan` block's editor gets through the editor-context
 * hook (`Platform\Blocks\ProvidesEditorContext`, D-PLT-15): the published
 * plans of the brand, from which the editor offers those of the chosen
 * event. Nothing is fetched afterwards.
 */
#[TypeScript]
final class PublicSeatplanEditorOptionsData extends Data
{
    /**
     * @param  list<PublicSeatplanEditorPlanData>  $plans
     */
    public function __construct(
        /** @var list<PublicSeatplanEditorPlanData> */
        #[DataCollectionOf(PublicSeatplanEditorPlanData::class)]
        public readonly array $plans,
    ) {}
}
