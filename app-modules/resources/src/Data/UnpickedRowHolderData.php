<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One line of the organiser's list of row tickets without a seat (#614,
 * D-RES-13): a live ticket of a row ticket that nobody has picked a seat for.
 * `holderName` is null while the ticket is not handed out ("not handed out" on
 * the page); the buyer is who has to hand it on. `lastReminderAt` is when the
 * person who was asked last got a reminder (the holder, else the buyer), null
 * if none was sent yet. `registrationUrl` is null unless the viewer may open
 * registrations. The group name is the clan's or team's (#615 lets the buyer
 * set it; null until then).
 */
#[TypeScript]
final class UnpickedRowHolderData extends Data
{
    public function __construct(
        public readonly string $admissionId,
        public readonly string $claimId,
        public readonly string $rowId,
        public readonly string $rowLabel,
        public readonly ?string $groupName,
        public readonly ?string $holderName,
        public readonly ?string $holderUsername,
        public readonly ?string $buyerName,
        public readonly ?string $buyerUsername,
        public readonly ?string $registrationUrl,
        public readonly ?string $lastReminderAt,
    ) {}
}
