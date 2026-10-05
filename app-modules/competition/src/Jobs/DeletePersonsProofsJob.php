<?php

declare(strict_types=1);

namespace Konventix\Competition\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Konventix\Competition\Actions\DeletePersonsProofs;

/**
 * Deletes an erased person's proof images off the request path (#322): the
 * `UserAnonymized` listener dispatches this instead of calling
 * `DeletePersonsProofs` itself, because a storage failure while deleting
 * objects must never break Identity's anonymization fan-out. Carries the user
 * id only. The action is idempotent, so a retry after a partial run is safe;
 * the GDPR handler path stays synchronous (Compliance retries its handlers).
 */
final class DeletePersonsProofsJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    public function __construct(public readonly string $userId) {}

    public function handle(): void
    {
        DeletePersonsProofs::forever($this->userId);
    }
}
