<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One ticket of a row ticket on the organiser's Row tickets tab (ADR-0090,
 * design §7.4): its holder by name (the console shows real names, D-RES-14)
 * or none — "not handed out" — and the place of the row it is bound to, if
 * the holder picked one. Numbered in issue order.
 */
#[TypeScript]
final class RowTicketSeatData extends Data
{
    public function __construct(
        public readonly string $admissionId,
        public readonly int $number,
        public readonly ?string $holderName,
        public readonly ?string $holderUsername,
        public readonly ?string $placeId,
        public readonly ?string $placeRef,
        public readonly ?string $bookingId,
    ) {}
}
