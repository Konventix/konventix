<?php

declare(strict_types=1);

namespace Konventix\Platform\DryRun;

use RuntimeException;

/**
 * A dry run reached an outside effect that has no honest simulation (#735):
 * a payment provider, say. Refusing is the fail-closed answer; the API turns
 * it into a 409 `dry_run_blocked`, so the caller learns that the real run
 * would have done something the dry run cannot show.
 */
final class DryRunBlocked extends RuntimeException
{
    public function __construct(public readonly string $effect)
    {
        parent::__construct("This request cannot run dry: it would reach {$effect}.");
    }
}
