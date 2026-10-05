<?php

declare(strict_types=1);

namespace Konventix\GameOps\Jobs\Concerns;

use Konventix\GameOps\Servers\ProviderUnavailable;

/**
 * A provider that says when to come back (a `Retry-After` on a 503, spec
 * §7.1) is obeyed instead of the job's own backoff. Used by every job that
 * calls the server provider.
 */
trait HonoursRetryAfter
{
    /**
     * Releases the job for the provider's delay and returns true; false when
     * the provider named no delay and the exception should propagate to the
     * job's backoff.
     */
    private function releaseAfterProvider(ProviderUnavailable $exception): bool
    {
        if ($exception->retryAfterSeconds === null) {
            return false;
        }

        $this->release($exception->retryAfterSeconds);

        return true;
    }
}
