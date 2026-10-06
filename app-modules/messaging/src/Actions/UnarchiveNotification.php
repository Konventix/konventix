<?php

declare(strict_types=1);

namespace Konventix\Messaging\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Messaging\Inbox\InboxChangeBroadcaster;
use Konventix\Messaging\Models\InboxNotification;

/**
 * Moves an archived notification back to the inbox (#315). It stays read —
 * archiving implied it — so the unread count does not move. Idempotent.
 */
final class UnarchiveNotification
{
    public function handle(InboxNotification $notification): InboxNotification
    {
        return DB::transaction(function () use ($notification): InboxNotification {
            if ($notification->archived_at === null) {
                return $notification;
            }

            $notification->forceFill(['archived_at' => null])->save();

            $id = (string) $notification->getKey();
            $recipientId = $notification->recipient_id;

            DB::afterCommit(fn () => app(InboxChangeBroadcaster::class)->send($recipientId, 'unarchived', [$id]));

            return $notification;
        });
    }
}
