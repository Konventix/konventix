<?php

declare(strict_types=1);

namespace Konventix\Support\Listeners;

use Konventix\Identity\Events\AccountsMerged;
use Konventix\Platform\Accounts\AccountMergeReport;
use Konventix\Support\Models\SupportRequest;
use Konventix\Support\Models\SupportRequestMessage;

/**
 * #285 (spec B8): the person's support requests and every reply they
 * wrote (authored content moves, operator 2026-10-05) follow an account
 * merge, so the reporter keeps reaching their threads. The assignee
 * (`assigned_to_user_id`) is the desk's and stays; so does the
 * `context.userId` snapshot taken when the request was filed. Not
 * brand-owned, ungated, inside the merge transaction. Writes this
 * module's own tables directly (ledger R8-D6).
 */
final class MoveSupportDataOnAccountsMerged
{
    private const string MODULE = 'support';

    public function handle(AccountsMerged $event): void
    {
        $report = app(AccountMergeReport::class);

        $report->record(self::MODULE, 'Support requests', SupportRequest::query()
            ->where('user_id', $event->mergedUserId)
            ->update(['user_id' => $event->survivingUserId]));

        $report->record(self::MODULE, 'Support messages written', SupportRequestMessage::query()
            ->where('author_user_id', $event->mergedUserId)
            ->update(['author_user_id' => $event->survivingUserId]));
    }
}
