<?php

declare(strict_types=1);

namespace Konventix\Support\Actions\Concerns;

use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Support\Models\SupportRequest;
use Konventix\Support\Scope\VisibleRequests;

/**
 * The console row half of ADR-0015 for Support (addendum §4): after the
 * dispatcher has checked the capability, a person may act only on a request
 * they may see — {@see VisibleRequests}. System actors pass. An Action handed
 * no request is refused for people, which is the safe failure.
 */
trait ChecksSupportScope
{
    /**
     * @param  array<int|string, mixed>  $arguments
     */
    private function mayActOnRows(Actor $actor, array $arguments): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        $requests = array_filter($arguments, fn (mixed $argument): bool => $argument instanceof SupportRequest);

        if ($requests === []) {
            return false;
        }

        foreach ($requests as $request) {
            if (! VisibleRequests::allows($actor, $request)) {
                return false;
            }
        }

        return true;
    }
}
