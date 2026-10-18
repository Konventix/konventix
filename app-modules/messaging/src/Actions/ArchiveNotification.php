<?php

declare(strict_types=1);

namespace Konventix\Messaging\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Messaging\Actions\Concerns\ChecksOwnRecipient;
use Konventix\Messaging\Events\NotificationArchived;
use Konventix\Messaging\Events\NotificationRead;
use Konventix\Messaging\Inbox\InboxChangeBroadcaster;
use Konventix\Messaging\Models\InboxNotification;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * Archives one inbox notification (#315). Archiving implies read: an unread
 * row becomes read in the same write (and emits `NotificationRead`, the one
 * contract event for "seen"); a read row keeps the time it was first read.
 * Idempotent: an archived row stays as it is and emits nothing. Events go out
 * after the commit.
 */
final class ArchiveNotification implements AuthorizesRows, AuthorizingAction
{
    use ChecksOwnRecipient;

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->ownsNotification($actor, $arguments[0] ?? null);
    }

    public function handle(InboxNotification $notification): InboxNotification
    {
        return DB::transaction(function () use ($notification): InboxNotification {
            // Locked and read again: the caller's copy may be stale (a second tab, a
            // double click), and the already-archived and was-unread decisions below
            // must see the committed row, or two requests would each announce it.
            // The caller already found the row through its host's scope; the lock
            // read only needs the key.
            $notification = InboxNotification::withoutBrandScope()
                ->whereKey($notification->getKey())
                ->lockForUpdate()
                ->first() ?? $notification;

            if ($notification->archived_at !== null) {
                return $notification;
            }

            $now = now();
            $wasUnread = $notification->read_at === null;

            $notification->forceFill(['archived_at' => $now, 'read_at' => $notification->read_at ?? $now])->save();

            $id = (string) $notification->getKey();
            $recipientId = $notification->recipient_id;

            DB::afterCommit(function () use ($wasUnread, $id, $recipientId, $now): void {
                if ($wasUnread) {
                    event(new NotificationRead($id, $recipientId, $now->toIso8601String()));
                }

                event(new NotificationArchived($id, $recipientId, $now->toIso8601String()));
                app(InboxChangeBroadcaster::class)->send($recipientId, 'archived', [$id]);
            });

            return $notification;
        });
    }
}
