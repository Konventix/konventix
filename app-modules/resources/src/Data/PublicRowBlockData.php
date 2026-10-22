<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The places one row ticket blocks on a public seat plan (ADR-0090, D-RES-14):
 * their element ids — which the public plan already prints — and, **only
 * where the event lets the plan name people** (ADR-0089), the group name the
 * buyer gave the row. With the event's switch off `groupName` is null and the
 * claim's name was never read.
 *
 * Nothing else of the ticket is here: no row label (the public document stays
 * without rows), no claim, registration or user id, no seat count. The places
 * read `blocked` in the occupancy's `places`; this says which of the blocked
 * ones are one row ticket's, so the plan can say "Blocked by row ticket"
 * rather than "Not available".
 */
#[TypeScript]
final class PublicRowBlockData extends Data
{
    /**
     * @param  list<string>  $placeIds
     */
    public function __construct(
        /** @var list<string> */
        public readonly array $placeIds,
        public readonly ?string $groupName = null,
    ) {}
}
