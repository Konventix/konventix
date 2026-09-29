<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Illuminate\Support\Facades\Gate;
use Konventix\Competition\Enums\Permission;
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

    public static function current(): self
    {
        return new self(
            manageSchedule: Gate::allows(Permission::ManageSchedule->value),
            manageCompetitions: Gate::allows(Permission::ManageCompetitions->value),
            recordResults: Gate::allows(Permission::RecordResults->value),
            correctResults: Gate::allows(Permission::CorrectResults->value),
            checkInEntrants: Gate::allows(Permission::CheckInEntrants->value),
        );
    }
}
