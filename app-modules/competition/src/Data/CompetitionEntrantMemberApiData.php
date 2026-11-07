<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Data;

/** A player on an entry's roster (#687): the person's id and the name the tournament shows. */
final class CompetitionEntrantMemberApiData extends Data
{
    public function __construct(
        public readonly string $userId,
        public readonly string $displayName,
    ) {}
}
