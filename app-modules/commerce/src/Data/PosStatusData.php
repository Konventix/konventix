<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The cash desk's poll after a booking: whether the order is settled and which
 * tickets Admission has issued for its registrations. Absent tickets are normal
 * for a few seconds; `ready` says when the desk may stop asking.
 */
#[TypeScript]
final class PosStatusData extends Data
{
    /**
     * @param  list<PosTicketData>  $tickets
     */
    public function __construct(
        public readonly bool $paid,
        public readonly int $expected,
        public readonly array $tickets,
        public readonly bool $ready,
    ) {}
}
