<?php

declare(strict_types=1);

namespace Konventix\Content\Listeners;

use Konventix\Content\Models\ContentEntry;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Platform\Accounts\AccountMergeReport;

/**
 * #285 (spec B8; operator 2026-10-05: authored content moves): news, pages
 * and announcements the closed account wrote now name the survivor as
 * their author. Comments and likes on entries live in Platform's
 * interactions since 2026-10-03 and move there. The closed account's
 * `content_authors` name projection stays; nothing points at it any more.
 *
 * Merge listeners write their module's primary tables directly (R8-D6): the
 * merge is a data move inside one transaction, not a domain action.
 */
final class MoveContentDataOnAccountsMerged
{
    public function handle(AccountsMerged $event): void
    {
        app(AccountMergeReport::class)->record('content', 'Authored news and pages', ContentEntry::withoutBrandScope()
            ->where('author_user_id', $event->mergedUserId)
            ->update(['author_user_id' => $event->survivingUserId]));
    }
}
