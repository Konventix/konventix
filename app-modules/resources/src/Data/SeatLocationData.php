<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The answer of `GET admin/events/{event}/seating/seats` (D-RES-04, F3c): one
 * entry per ticket asked about and one per person, in the order asked, each
 * with the places found for it. A ticket or a person of another event, or one
 * that does not exist, is an entry with no places — the console does not say
 * which of the two it is.
 */
#[TypeScript]
final class SeatLocationData extends Data
{
    /**
     * @param  list<LocatedSeatData>  $admissions
     * @param  list<LocatedSeatData>  $users
     */
    public function __construct(
        #[DataCollectionOf(LocatedSeatData::class)]
        public readonly array $admissions,
        #[DataCollectionOf(LocatedSeatData::class)]
        public readonly array $users,
    ) {}
}
