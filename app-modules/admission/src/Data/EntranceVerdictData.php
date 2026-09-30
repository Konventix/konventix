<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Support\TicketReference;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the server answers a door device that checked a guest in or out by
 * name (entrance PWA design §5.6): the verdict the client turns into its
 * normal green / red screen. Ticket reference and type label only — the
 * verdict never carries a name (spec §6.4). `duplicate` marks a replay of a
 * `client_scan_id` the server already knew.
 */
#[TypeScript]
final class EntranceVerdictData extends Data
{
    public function __construct(
        public readonly string $clientScanId,
        #[LiteralTypeScriptType("'accepted' | 'rejected'")]
        public readonly string $result,
        public readonly ?string $reasonCode,
        #[LiteralTypeScriptType("'in' | 'out'")]
        public readonly string $direction,
        public readonly string $admissionId,
        public readonly string $ticketReference,
        public readonly string $typeLabel,
        public readonly ?string $dayId,
        public readonly bool $duplicate,
    ) {}

    public static function of(CheckIn $checkIn, Admission $admission, string $typeLabel, bool $duplicate): self
    {
        return new self(
            clientScanId: $checkIn->client_scan_id,
            result: $checkIn->result->value,
            reasonCode: $checkIn->reason_code,
            direction: $checkIn->direction,
            admissionId: $admission->id,
            ticketReference: TicketReference::of($admission->id),
            typeLabel: $typeLabel,
            dayId: $checkIn->event_day_id,
            duplicate: $duplicate,
        );
    }
}
