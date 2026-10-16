<?php

declare(strict_types=1);

namespace Konventix\Support\Escalation;

use Konventix\Messaging\Actions\ResolveBrandTimezone;

/**
 * The zone an escalation's wall clock is read in: the filing brand's
 * (Messaging's own setting, the one the digest quiet hours use), or the
 * application zone for a console filing. The night pause counts in it and
 * the detail page shows the next stage in it, so both ask here.
 */
final class EscalationTimezone
{
    public function __construct(private readonly ResolveBrandTimezone $brandTimezone) {}

    public function for(?string $filedOnBrandId): string
    {
        return $filedOnBrandId === null
            ? (string) config('app.timezone')
            : $this->brandTimezone->handle($filedOnBrandId);
    }
}
