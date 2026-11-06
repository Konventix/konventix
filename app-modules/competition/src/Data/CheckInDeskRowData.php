<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Competition\Enums\EntrantState;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One entrant on the check-in desk (design §6): the team, when it was checked
 * in, whether it may be, and the roster with who is at the door.
 */
#[TypeScript]
final class CheckInDeskRowData extends Data
{
    /**
     * @param  array<int, CheckInDeskMemberData>  $members
     */
    public function __construct(
        public readonly string $id,
        public readonly EntrantState $state,
        public readonly string $teamName,
        public readonly ?string $checkedInAt,
        public readonly bool $ready,
        #[DataCollectionOf(CheckInDeskMemberData::class)]
        public readonly array $members,
    ) {}
}
