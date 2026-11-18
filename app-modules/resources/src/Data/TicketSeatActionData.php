<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Resources' contribution to the ticket page (#292 §6.4): whether this
 * viewer may pick the ticket's seat, which place it sits on now, and the
 * seating mode — an `assign` claim shows the organiser's message instead
 * of a button. Null on the slot's props when the admission has no seat
 * claim or the viewer may not act on it.
 *
 * A crew ticket's seat (#803 follow-up) is the registration-level claim of the
 * crew-seat registration: `pickUrl` is then the registration's picker (the
 * ticket's own picker has no booking to show), `admissionId` stays the ticket's
 * and a crew seat cannot be "given up" from the ticket page (`pickUrl` set).
 */
#[TypeScript]
final class TicketSeatActionData extends Data
{
    public function __construct(
        public readonly string $admissionId,
        public readonly ?string $placeLabel,
        public readonly string $seatingMode,
        public readonly bool $noFreePlaces,
        public readonly bool $eventClosed = false,
        public readonly ?string $pickUrl = null,
    ) {}
}
