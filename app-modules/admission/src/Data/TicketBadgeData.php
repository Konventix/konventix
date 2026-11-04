<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Konventix\Admission\Labels\BadgeFieldSelection;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The holder's badge label settings on the ticket page (#655, D-BDG-03):
 * the five switches as they stand, whether a username exists (no username,
 * no QR), and whether the ticket type is locked on (a crew admission shows
 * its role, D-BDG-09). Sent to the holder only.
 */
#[TypeScript]
final class TicketBadgeData extends Data
{
    public function __construct(
        public readonly bool $username,
        public readonly bool $name,
        public readonly bool $seat,
        public readonly bool $ticketType,
        public readonly bool $socialHandles,
        public readonly bool $hasUsername,
        public readonly bool $ticketTypeLocked,
    ) {}

    public static function of(BadgeFieldSelection $selection, bool $hasUsername, bool $locked): self
    {
        return new self($selection->username, $selection->name, $selection->seat, $selection->ticketType, $selection->socialHandles, $hasUsername, $locked);
    }
}
