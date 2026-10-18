<?php

declare(strict_types=1);

namespace Konventix\Messaging\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Messaging\Actions\Concerns\ChecksOwnRecipient;
use Konventix\Messaging\Inbox\InboxChangeBroadcaster;
use Konventix\Messaging\Models\InboxNotification;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * Moves an archived notification back to the inbox (#315). It stays read —
 * archiving implied it — so the unread count does not move. Idempotent.
 */
final class UnarchiveNotification implements AuthorizesRows, AuthorizingAction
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
            // Locked and read again, like ArchiveNotification: a second tab's archive or
            // restore must not be decided on this caller's stale copy (#431). The caller
            // already found the row through its host's scope; the lock only needs the key.
            $notification = InboxNotification::withoutBrandScope()
                ->whereKey($notification->getKey())
                ->lockForUpdate()
                ->first() ?? $notification;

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
