<?php

declare(strict_types=1);

namespace Konventix\Messaging\Inbox;

use Illuminate\Support\Facades\Log;
use Konventix\Messaging\Events\InboxChanged;
use Konventix\Platform\Brands\BrandContext;
use Throwable;

/**
 * Sends `inbox.changed` to the person's other tabs. Only on a brand host: the
 * console's bell has no socket (its Reverb app carries no user channel,
 * #374), and a broadcast with no brand has no credentials to sign with. A
 * failed push is a warning — the archive already committed.
 */
final class InboxChangeBroadcaster
{
    /**
     * @param  'archived'|'unarchived'  $change
     * @param  list<string>  $ids  empty for a bulk change: the tabs refetch
     */
    public function send(string $recipientId, string $change, array $ids): void
    {
        if (! app(BrandContext::class)->hasBrand()) {
            return;
        }

        try {
            event(new InboxChanged($recipientId, $change, $ids));
        } catch (Throwable $failure) {
            report($failure);
            Log::warning('The inbox change could not be pushed to the other tabs.', ['recipient_id' => $recipientId, 'failure' => $failure::class]);
        }
    }
}
