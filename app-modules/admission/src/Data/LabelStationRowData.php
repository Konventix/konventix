<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Carbon\CarbonInterface;
use Konventix\Admission\Models\LabelStation;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row of the Label stations tab (#655): label, checkpoint (or event-wide),
 * status as the API would say it right now, liveness, and how many jobs are
 * open and failed (with the last failure's reason).
 */
#[TypeScript]
final class LabelStationRowData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly ?string $checkpointName,
        public readonly ?string $checkpointId,
        public readonly ?string $laneId,
        public readonly ?string $laneName,
        #[LiteralTypeScriptType("'active' | 'revoked' | 'expired'")]
        public readonly string $status,
        public readonly int $rotate,
        public readonly bool $printOnCheckIn,
        public readonly ?string $lastSeenAt,
        public readonly ?string $expiresAt,
        public readonly ?string $createdByName,
        public readonly string $createdAt,
        public readonly int $openJobs,
        public readonly int $failedJobs,
        public readonly ?string $lastFailure,
    ) {}

    public static function ofStation(LabelStation $station, ?string $checkpointName, ?string $createdByName, CarbonInterface $now, int $openJobs, int $failedJobs, ?string $lastFailure, ?string $laneName = null): self
    {
        $status = match (true) {
            $station->isRevoked() => 'revoked',
            ! $station->isUsableAt($now) => 'expired',
            default => 'active',
        };

        return new self(
            id: $station->id,
            label: $station->label,
            checkpointName: $checkpointName,
            checkpointId: $station->checkpoint_id,
            laneId: $station->lane_id,
            laneName: $laneName,
            status: $status,
            rotate: $station->rotate,
            printOnCheckIn: $station->print_on_check_in,
            lastSeenAt: $station->last_seen_at?->toIso8601String(),
            expiresAt: $station->expires_at?->toIso8601String(),
            createdByName: $createdByName,
            createdAt: $station->created_at?->toIso8601String() ?? $now->toIso8601String(),
            openJobs: $openJobs,
            failedJobs: $failedJobs,
            lastFailure: $lastFailure,
        );
    }
}
