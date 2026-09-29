<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Loading;

use Konventix\Competition\Board\Estimation\RoundShape;
use Konventix\Competition\Board\Estimation\StagePlanInput;
use Konventix\Competition\Board\Reconciliation\MatchFact;
use Konventix\Competition\Enums\StageFormat;
use Konventix\Competition\Models\Stage;

/** Everything the calculators need about one stage, read once (board design §5). */
final readonly class StageInputs
{
    /**
     * @param  list<RoundShape>  $shapes
     * @param  list<MatchFact>  $facts
     */
    public function __construct(
        public Stage $stage,
        public StagePlanInput $plan,
        public StageFormat $format,
        public int $bestOf,
        public array $shapes,
        public array $facts,
        public int $entrantCount,
    ) {}
}
