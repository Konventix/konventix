<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The place an admission sits on (#292 §4.4), as this module's
 * `admission_seats` read model knows it — projected off Resources' booking
 * events, never read from its tables (ADR-0004).
 *
 * A ticket of a row ticket (ADR-0090, #615) also carries the row's label, and
 * `wording` is the sentence every surface prints (`Support\SeatWording`):
 * "Reihe 3, Platz 4". While its holder has not chosen a seat in the row, the
 * ticket has no place of its own: `bookingId`, `placeRef` and `placeLabel` are
 * null and `wording` says "Reihe 3 – Platz noch nicht gewählt".
 */
#[TypeScript]
final class TicketSeatData extends Data
{
    public function __construct(
        public readonly ?string $bookingId,
        public readonly ?string $placeRef,
        public readonly ?string $placeLabel,
        public readonly ?string $rowLabel,
        public readonly string $wording,
    ) {}
}
