<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The row card of a row ticket on "Meine Registrierung" (ADR-0090, design
 * §7.4, D-REG-28): the row's label and seats, the people the ticket admits,
 * the group name, and whether the buyer may switch to another row now (after
 * confirmation, until the event starts; the page behind "Change row" says
 * why not otherwise). `label` is null while the ticket holds no row.
 */
#[TypeScript]
final class SeatSummaryRowData extends Data
{
    public function __construct(
        public readonly ?string $label,
        public readonly int $seatCount,
        public readonly int $people,
        public readonly int $picked,
        public readonly ?string $groupName,
        public readonly bool $mayChange,
    ) {}
}
