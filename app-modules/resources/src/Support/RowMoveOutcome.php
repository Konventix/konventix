<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

/**
 * What `MoveRowClaim` did (ADR-0090 point 6, design §7.3): the row the claim
 * holds now and the holders who lost their pick because the target row has
 * no place at their position — they are unpicked and told.
 */
final readonly class RowMoveOutcome
{
    /**
     * @param  list<string>  $unpickedAdmissionIds
     */
    public function __construct(
        public string $claimId,
        public string $seatRowId,
        public string $seatRowLabel,
        public int $seatCount,
        public array $unpickedAdmissionIds,
    ) {}
}
