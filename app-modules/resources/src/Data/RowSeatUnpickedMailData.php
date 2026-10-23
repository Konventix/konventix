<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The typed payload for `resources.row-seat-unpicked` (#614 registers the
 * template, #613's `MoveRowClaim` sends it): after the row of a row ticket
 * moved, each holder whose seat has no counterpart in the new row (the new row
 * is smaller than the old one) has an open seat again and is told so.
 * `previousRowLabel` is the row they sat in, `rowLabel` the row the group is in
 * now; `pickUrl` opens the picker of the holder's ticket.
 */
#[TypeScript]
final class RowSeatUnpickedMailData extends Data
{
    public function __construct(
        public readonly ?string $recipientName,
        public readonly string $eventName,
        public readonly string $eventStartsAt,
        public readonly string $previousRowLabel,
        public readonly string $rowLabel,
        public readonly ?string $pickUrl,
    ) {}
}
