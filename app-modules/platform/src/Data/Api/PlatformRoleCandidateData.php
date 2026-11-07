<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Api;

use Spatie\LaravelData\Data;

/** One person the assign field offers (#741): personal data, shown only to a caller who may assign roles. */
final class PlatformRoleCandidateData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $email,
        public readonly string $username,
    ) {}
}
