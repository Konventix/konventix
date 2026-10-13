<?php

declare(strict_types=1);

namespace Konventix\Compliance\Listeners;

use Konventix\Compliance\Enums\DataSubjectRequestState;
use Konventix\Compliance\Models\Consent;
use Konventix\Compliance\Models\DataSubjectRequest;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Platform\Accounts\AccountMergeReport;
use Konventix\Platform\Caching\RequestMemo;

/**
 * #285 (spec B8): consent records follow the person to the surviving
 * account — the person who agreed is the same person. No unique index on
 * `consents`, so a set-based update cannot collide; `GrantConsent`'s
 * "one active consent per version" is an application rule and tolerates
 * a second active row.
 *
 * Data-subject requests stay where they were filed: the statutory clock
 * and the verification belong to that request. An open one is reported so
 * the operator finishes it. The audit log is never rewritten.
 */
final class MoveComplianceDataOnAccountsMerged
{
    private const string MODULE = 'compliance';

    public function handle(AccountsMerged $event): void
    {
        $report = app(AccountMergeReport::class);

        $open = DataSubjectRequest::query()
            ->where('subject_id', $event->mergedUserId)
            ->whereIn('state', [DataSubjectRequestState::Received->value, DataSubjectRequestState::InProgress->value])
            ->count();

        for ($i = 0; $i < $open; $i++) {
            $report->conflict(self::MODULE, 'Open data-subject request', 'Stays with the closed account; finish it there.');
        }

        $report->record(self::MODULE, 'Consent records', Consent::withoutBrandScope()
            ->where('subject_id', $event->mergedUserId)
            ->update(['subject_id' => $event->survivingUserId]));

        // The bulk update fires no Consent events: drop the request's memoised
        // outstanding-consent answers so a same-request re-check is not stale.
        app(RequestMemo::class)->forgetPrefix('compliance.');
    }
}
