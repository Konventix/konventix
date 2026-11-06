<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Data;

/**
 * One ticket of an unplaced claim and the person who holds it, if anyone.
 */
final class UnplacedClaimAdmissionData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly ?string $holderName,
    ) {}
}
