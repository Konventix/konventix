<?php

declare(strict_types=1);

namespace Konventix\Platform\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * Somebody searched the console and personal data came back (D-SRC-07, #677):
 * the trail says who (Compliance takes the signed-in person as the actor),
 * when, and how many rows and how many of them showed a person.
 *
 * **Never the term.** Half a name typed into a search box is personal data about
 * somebody who is not the subject of the entry; the counts are what an auditor
 * needs to tell a lookup from a trawl (the door search works the same way,
 * `EntranceSearchPerformed`). A search whose rows show no person leaves no entry.
 * Scalars only (ADR-0004).
 */
final readonly class ConsoleSearchPerformed implements AuditableEvent
{
    public function __construct(
        public int $resultCount,
        public int $personalCount,
        public string $scope,
        public int $brandCount,
        public ?string $brandId,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'platform.console-search',
            brandId: $this->brandId,
            actorUserId: null,
            context: [
                'result_count' => $this->resultCount,
                'personal_count' => $this->personalCount,
                'scope' => $this->scope,
                'brand_count' => $this->brandCount,
            ],
        );
    }
}
