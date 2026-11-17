<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Competition\Enums\CheckInMode;
use Konventix\Competition\Enums\CompetitionPriority;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\GameServerResultMode;
use Konventix\Competition\Enums\ProofPolicy;
use Konventix\Competition\Enums\ResultSubmissionMode;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Stage;
use Spatie\LaravelData\Data;

/**
 * A competition as the token API answers it (#666): its id, lifecycle state
 * and counts, then every field of `CompetitionData` flat, so a read can be
 * edited and sent back as the whole body of an update.
 *
 * It names no entrant: `entrantCount` is how many hold a slot (the number the
 * participant limit is measured against, incomplete rosters included), and
 * `stageGenerated` says the bracket is drawn, from which the first stage's
 * format is frozen (`UpdateCompetition`). The three moments are ISO 8601
 * instants with an offset, as the console form sends them.
 */
final class CompetitionApiData extends Data
{
    /**
     * @param  array<string, mixed>|null  $stageSettings
     */
    public function __construct(
        public readonly string $id,
        public readonly CompetitionStatus $status,
        public readonly ?string $publishedAt,
        public readonly int $entrantCount,
        public readonly bool $stageGenerated,
        public readonly string $eventId,
        public readonly string $disciplineId,
        public readonly string $name,
        public readonly string $slug,
        public readonly string $stageName,
        public readonly string $stageFormat,
        public readonly CheckInMode $checkInMode,
        public readonly int $checkInOpensMinutesBefore,
        public readonly bool $requiresEventCheckIn,
        public readonly ResultSubmissionMode $resultSubmissionMode,
        public readonly ProofPolicy $proofPolicy,
        public readonly ?string $description,
        public readonly ?string $rules,
        public readonly ?int $maxEntrants,
        public readonly ?string $signupOpensAt,
        public readonly ?string $signupClosesAt,
        public readonly ?string $startsAt,
        public readonly ?array $stageSettings,
        public readonly ?string $mustFinishBy,
        public readonly CompetitionPriority $priority,
        public readonly ?GameServerResultMode $gameServerResults,
        public readonly int $gameServerConfirmMinutes,
    ) {}

    /**
     * The form fields come from `CompetitionData::ofCompetition()`, so the two
     * cannot disagree about what a competition holds.
     */
    public static function ofCompetition(Competition $competition, ?Stage $stage, int $entrantCount): self
    {
        $form = CompetitionData::ofCompetition($competition, $stage);

        return new self(
            id: (string) $competition->getKey(),
            status: $competition->status,
            publishedAt: $competition->published_at?->toIso8601String(),
            entrantCount: $entrantCount,
            stageGenerated: $stage?->isGenerated() ?? false,
            eventId: $form->eventId,
            disciplineId: $form->disciplineId,
            name: $form->name,
            slug: $form->slug,
            stageName: $form->stageName,
            stageFormat: $form->stageFormat,
            checkInMode: $form->checkInMode,
            checkInOpensMinutesBefore: $form->checkInOpensMinutesBefore,
            requiresEventCheckIn: $form->requiresEventCheckIn,
            resultSubmissionMode: $form->resultSubmissionMode,
            proofPolicy: $form->proofPolicy,
            description: $form->description,
            rules: $form->rules,
            maxEntrants: $form->maxEntrants,
            signupOpensAt: $form->signupOpensAt,
            signupClosesAt: $form->signupClosesAt,
            startsAt: $form->startsAt,
            stageSettings: $form->stageSettings,
            mustFinishBy: $form->mustFinishBy,
            priority: $form->priority,
            gameServerResults: $form->gameServerResults,
            gameServerConfirmMinutes: $form->gameServerConfirmMinutes,
        );
    }
}
