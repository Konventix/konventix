<?php

declare(strict_types=1);

namespace Konventix\Admission\Support;

use Konventix\Admission\Models\LabelStation;

/**
 * A freshly enrolled label station with its plaintext token, the only moment
 * the token exists outside the Pi (#655). The caller shows it once.
 */
final readonly class IssuedLabelStation
{
    public function __construct(
        public LabelStation $station,
        public string $token,
    ) {}
}
