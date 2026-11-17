<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Konventix\Resources\Enums\SeatRowState;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row as the plan editor sees it (ADR-0090, design §4.4): whether a row
 * claim holds it and, if so, whose. Read from the projection and the claim
 * when the page loads — the row itself (label, switch, members) is the
 * document's. The holder is the claim's registrant by name when the
 * directory can name them, and the registration by id and console link when
 * the viewer may open registrations; `groupName` is the buyer's name for the
 * group, null until someone sets it. Console only, never a public answer.
 */
#[TypeScript]
final class SeatRowStateData extends Data
{
    public function __construct(
        public readonly SeatRowState $state,
        public readonly ?string $claimId = null,
        public readonly ?string $registrationId = null,
        public readonly ?string $holderName = null,
        public readonly ?string $holderUsername = null,
        public readonly ?string $registrationUrl = null,
        public readonly ?string $groupName = null,
    ) {}
}
