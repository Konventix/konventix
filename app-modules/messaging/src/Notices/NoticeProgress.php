<?php

declare(strict_types=1);

namespace Konventix\Messaging\Notices;

use Carbon\CarbonImmutable;

/**
 * How far one notice has come, in ids (#649 AP4): what a module that keeps
 * its own follow-up notices needs from the chain. Support's reply notices go
 * to everybody the chain has reached so far (D-ESC-06), and to nobody while a
 * delayed stage 1 is still pending — both are answers about the chain, so
 * Messaging gives them, and the module never reads Messaging's tables
 * (ADR-0004).
 *
 * - `reachedPositions`: the stage positions reached, in order; a stage that
 *   reached nobody still counts (D-ESC-09).
 * - `notifiedUserIds`: everybody notified at any reached stage, once each.
 * - `nextStageAt`: when the next stage is due; null when nothing is pending.
 */
final readonly class NoticeProgress
{
    /**
     * @param  list<int>  $reachedPositions
     * @param  list<string>  $notifiedUserIds
     */
    public function __construct(
        public string $noticeId,
        public string $operatorId,
        public ?string $brandId,
        public array $reachedPositions,
        public array $notifiedUserIds,
        public ?CarbonImmutable $nextStageAt,
        public bool $acknowledged,
    ) {}

    public function hasReachedAStage(): bool
    {
        return $this->reachedPositions !== [];
    }

    /** A stage 1 with a delay or inside its night pause is armed but has not fired yet. */
    public function awaitsFirstStage(): bool
    {
        return $this->reachedPositions === [] && $this->nextStageAt !== null;
    }
}
