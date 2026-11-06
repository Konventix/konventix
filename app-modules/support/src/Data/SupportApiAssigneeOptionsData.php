<?php

declare(strict_types=1);

namespace Konventix\Support\Data;

use Spatie\LaravelData\Data;

/**
 * The accounts a report can be handed to, for the token API (#683): the
 * console picker's list, with names and addresses of staff.
 */
final class SupportApiAssigneeOptionsData extends Data
{
    /**
     * @param  list<SupportAssigneeOptionData>  $assignees
     */
    public function __construct(public readonly array $assignees) {}
}
