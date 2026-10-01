<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Api\Attributes;

use Attribute;

/**
 * The JSON envelope an endpoint answers: `{data: <schema>}`, a cursor list
 * `{data: [<schema>], meta, links}`, or a batch `{data: [BatchItemResult]}`.
 * The payload is a Data class or, for the maps controllers build by hand, a
 * `shape` (property => type, the notation of `Endpoint::$requestShape`; a
 * one-element list holds the shape of the items when `data` is a plain array); no
 * `data` and no `shape` is a free-form object. Shapes list the stable keys and
 * leave the object open, so a documented key never lies and a new one is not a
 * breaking change.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final readonly class Returns
{
    /**
     * @param  class-string|null  $data
     * @param  array<array-key, mixed>  $shape
     * @param  array<string, mixed>  $extra  top-level keys beside `data` (same notation as `shape`)
     */
    public function __construct(
        public ?string $data = null,
        public bool $list = false,
        public bool $batch = false,
        public array $shape = [],
        public int $status = 200,
        public array $extra = [],
    ) {}
}
