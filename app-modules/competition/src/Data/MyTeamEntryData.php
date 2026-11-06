<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Competition\Enums\CheckInMode;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Enums\WithdrawalReason;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One competition a team of the viewer is entered in, on "My tournaments"
 * (design §5, §6): its state, why it was withdrawn, and what the check-in
 * button needs. `checkInMode` is sent so the page can say why there is no
 * button.
 */
#[TypeScript]
final class MyTeamEntryData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly EntrantState $state,
        public readonly ?WithdrawalReason $withdrawalReason,
        public readonly ?string $withdrawalLabel,
        public readonly string $competitionName,
        public readonly ?CompetitionStatus $competitionStatus,
        public readonly ?CheckInMode $checkInMode,
        public readonly ?string $checkedInAt,
        public readonly ?string $checkInOpensAt,
        public readonly bool $canCheckIn,
    ) {}
}
