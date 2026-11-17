<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Konventix\Resources\Enums\RowTicketStatus;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row ticket on the organiser's Row tickets tab (ADR-0090, design §7.4,
 * D-REG-28): the row and its group name, the buyer, "6 people · 10 seats",
 * how many holders picked, where it stands and its tickets. Console only,
 * built by `Support\RowTicketsReader` from claims `RowClaimsAdminQuery`
 * found. `holdExpiresAt` is the checkout clock while `status` is `held`;
 * `dueOn` and `overdue` stay empty until #614's projection of the open
 * payment fills them.
 */
#[TypeScript]
final class RowTicketData extends Data
{
    /**
     * @param  list<RowTicketSeatData>  $tickets
     */
    public function __construct(
        public readonly string $claimId,
        public readonly string $registrationId,
        public readonly ?string $registrationUrl,
        public readonly ?string $buyerName,
        public readonly ?string $buyerUsername,
        public readonly ?string $seatRowId,
        public readonly ?string $rowLabel,
        public readonly ?string $groupName,
        public readonly bool $groupsOnly,
        public readonly int $people,
        public readonly int $seatCount,
        public readonly int $picked,
        public readonly RowTicketStatus $status,
        public readonly ?string $holdExpiresAt,
        public readonly ?string $dueOn,
        public readonly bool $overdue,
        /** @var list<RowTicketSeatData> */
        #[DataCollectionOf(RowTicketSeatData::class)]
        public readonly array $tickets,
    ) {}
}
