<?php

declare(strict_types=1);

namespace Konventix\Registration\Data;

use Spatie\LaravelData\Data;

/**
 * What a bulk approval did (#738): the ids it approved, and the ids it
 * skipped (unknown or out of reach, in the wrong state, or on a type that
 * needs no approval).
 */
final class RegistrationBulkApprovalData extends Data
{
    /**
     * @param  list<string>  $approvedIds
     * @param  list<string>  $skippedIds
     */
    public function __construct(
        public readonly array $approvedIds,
        public readonly array $skippedIds,
    ) {}
}
