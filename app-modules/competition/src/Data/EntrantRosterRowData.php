<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Enums\WithdrawalReason;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One entrant on the console's Entrants page (design §5.2, §5.4): its state,
 * the team behind it with the code the captain shares, the seats still
 * missing and the roster.
 */
#[TypeScript]
final class EntrantRosterRowData extends Data
{
    /**
     * @param  array<int, EntrantRosterMemberData>  $members
     */
    public function __construct(
        public readonly string $id,
        public readonly EntrantState $state,
        public readonly ?WithdrawalReason $withdrawalReason,
        public readonly string $teamId,
        public readonly string $teamName,
        public readonly ?string $inviteCode,
        public readonly int $missing,
        #[DataCollectionOf(EntrantRosterMemberData::class)]
        public readonly array $members,
    ) {}
}
