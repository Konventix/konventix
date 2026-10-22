<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The signed-in viewer's own seats on one public plan (D-RES-07), fetched by
 * the block after it has loaded so the block itself stays the same for every
 * viewer: the places this person's claim or tickets occupy on that plan, and
 * the address of the booking picker they may use (relative, null when they
 * may seat nothing for the event).
 */
#[TypeScript]
final class MySeatplanData extends Data
{
    /**
     * @param  list<string>  $placeIds
     */
    public function __construct(
        /** @var list<string> */
        public readonly array $placeIds,
        public readonly ?string $pickerUrl,
    ) {}
}
