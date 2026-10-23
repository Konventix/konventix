<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The group name of a row ticket on the buyer's own page (ADR-0090, D-RES-14,
 * slot `registration.mine.show`): the name as it stands, the row it names, and
 * whether the buyer can still change it — until the event starts and while it
 * is not closed (D-RES-15, ADR-0092); after that only the organisers can, and
 * the page shows the name without the field.
 *
 * `maxLength` is `SetRowGroupName::MAX_LENGTH`, sent so the field never
 * restates the limit. Null for a registration without a row ticket.
 */
#[TypeScript]
final class RowGroupFormData extends Data
{
    public function __construct(
        public readonly string $registrationId,
        public readonly ?string $groupName,
        public readonly ?string $rowLabel,
        public readonly bool $canEdit,
        public readonly int $maxLength,
    ) {}
}
