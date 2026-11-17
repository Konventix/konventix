<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Konventix\Resources\Enums\RowAwaiting;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One line of the organiser's list of open row tickets (#614, D-RES-10,
 * design §8, R8): a row held for a registration that waits for an approval, an
 * unpaid transfer or invoice, or a payment at the entrance. `awaiting` says
 * which; `dueOn` is a bank transfer's calendar day (`Y-m-d`) and `overdue`
 * says it has passed on the brand's own calendar (computed, never stored,
 * ADR-0071 point 7). `since` is when the claim began to wait for that reason.
 *
 * `rowLabel` is null for a claim that holds no row right now. `seats` is the
 * row's seat count — what the row ticket blocks. `registrationUrl` is null
 * unless the viewer may open registrations, and `listUrl` the existing manual
 * cancellation list of the reason (Commerce's orders awaiting settlement for a
 * transfer, the event's door desk for the entrance), null for a reason that has
 * none or a viewer who may not open it. Cancelling is always the operator's
 * hand there; nothing here does it.
 */
#[TypeScript]
final class PendingRowTicketData extends Data
{
    public function __construct(
        public readonly string $claimId,
        public readonly ?string $rowLabel,
        public readonly int $seats,
        public readonly ?string $groupName,
        public readonly ?string $buyerName,
        public readonly ?string $buyerUsername,
        public readonly RowAwaiting $awaiting,
        public readonly ?string $dueOn,
        public readonly bool $overdue,
        public readonly string $since,
        public readonly ?string $registrationUrl,
        public readonly ?string $listUrl,
    ) {}
}
