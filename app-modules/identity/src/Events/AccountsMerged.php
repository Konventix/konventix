<?php

declare(strict_types=1);

namespace Konventix\Identity\Events;

use Illuminate\Support\Str;
use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;
use Konventix\Platform\Accounts\AccountMergeReport;

/**
 * Contract event (SPEC.md): two accounts belonging to the same person were
 * combined into one (#81, `Actions\MergeUserAccounts`). `survivingUserId`
 * keeps its ULID and stays reachable; `mergedUserId` is now a tombstone
 * (`AccountState::Merged`) with its credentials cleared.
 *
 * Dispatched inside the merge transaction (spec B8): every module's
 * `Move<Module>DataOnAccountsMerged` listener runs in it, and a throw rolls
 * the merge back. Auditable: Compliance's wildcard subscriber runs after
 * every specific listener of the same dispatch (`Dispatcher::getListeners()`
 * appends wildcards), so `auditEntry()` reads the finished report.
 */
final class AccountsMerged implements AuditableEvent
{
    public function __construct(
        public readonly string $survivingUserId,
        public readonly string $mergedUserId,
        /**
         * The operator account that performed the merge — an authenticated,
         * permissioned action (`Permission::ManageUsers`), never self-service
         * (see the Action's docblock for why). Kept for the audit trail a
         * decision this hard to undo deserves.
         */
        public readonly string $performedByUserId,
        public readonly string $mergedAt,
    ) {}

    /**
     * Counts only — never an id of another person (spec B8). The report is
     * read at call time: the wildcard audit subscriber runs after the
     * modules' listeners have written into it.
     */
    public function auditEntry(): AuditEntry
    {
        $report = app(AccountMergeReport::class)->toArray();

        $context = [
            'merged_user_id' => $this->mergedUserId,
            'conflicts' => count($report['conflicts']),
        ];

        foreach ($report['moved'] as $line) {
            // Two labels can slug to one key: sum them, never overwrite.
            $key = 'moved.'.$line['module'].'.'.Str::slug($line['what'], '_');
            $context[$key] = ($context[$key] ?? 0) + $line['count'];
        }

        return new AuditEntry(
            action: 'identity.accounts.merged',
            subjectId: $this->survivingUserId,
            actorUserId: $this->performedByUserId,
            context: $context,
        );
    }
}
