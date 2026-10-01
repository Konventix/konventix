<?php

declare(strict_types=1);

namespace Konventix\Platform\ExternalReferences;

final readonly class ClaimResult
{
    public function __construct(public string $id, public bool $created) {}
}
