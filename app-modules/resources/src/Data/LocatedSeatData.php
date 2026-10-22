<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The places of one ticket or one person, as asked for (D-RES-04, F3c): the
 * id the desk sent, and the places it found — empty when nobody seated them.
 * `fromRegistration` is set for a ticket that has no place of its own but
 * whose registration holds places without a ticket binding (#103): those are
 * the ones the attendee list names for it, and the desk says so instead of
 * claiming they are this ticket's.
 */
#[TypeScript]
final class LocatedSeatData extends Data
{
    /**
     * @param  list<LocatedPlaceData>  $places
     */
    public function __construct(
        public readonly string $subjectId,
        public readonly bool $fromRegistration,
        #[DataCollectionOf(LocatedPlaceData::class)]
        public readonly array $places,
    ) {}
}
