<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Competition\Desk\DeskPowers;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** What the viewer may do on the board (board design §9.1). Per viewer, never cached. */
#[TypeScript]
final class BoardPowersData extends Data
{
    public function __construct(
        public readonly bool $manageSchedule,
        public readonly bool $manageCompetitions,
        public readonly bool $recordResults,
        public readonly bool $correctResults,
        public readonly bool $checkInEntrants,
    ) {}

    /** From the viewer's desk powers (ADR-0015 step 4, R25). Per viewer, never cached. */
    public static function of(DeskPowers $powers): self
    {
        return new self(
            manageSchedule: $powers->manageSchedule,
            manageCompetitions: $powers->manageCompetitions,
            recordResults: $powers->recordResults,
            correctResults: $powers->correctResults,
            checkInEntrants: $powers->checkInEntrants,
        );
    }
}
