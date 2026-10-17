<?php

declare(strict_types=1);

namespace Konventix\Support\Escalation;

/**
 * One configured stage as stored: its timing and the unresolved targets it
 * names. The settings page edits this; the escalation reads the resolved
 * {@see EscalationStage}.
 */
final readonly class ConfiguredEscalationStage
{
    public function __construct(
        public int $position,
        public int $delayMinutes,
        public bool $pauseAtNight,
        public EscalationTargets $targets,
    ) {}
}
