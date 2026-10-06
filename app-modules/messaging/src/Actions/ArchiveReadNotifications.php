<?php

declare(strict_types=1);

namespace Konventix\Messaging\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Messaging\Events\NotificationArchived;
use Konventix\Messaging\Inbox\InboxChangeBroadcaster;
use Konventix\Messaging\Inbox\InboxScope;

/**
 * "Archive read" (#315): everything in the inbox that was already read, within
 * what this host's bell shows (`InboxScope`). Unread rows are never touched —
 * "Mark all read" is the other bulk action. One `NotificationArchived` per
 * row, one broadcast for the lot — which names no ids, so the other tabs
 * refetch instead of patching a list that may be long.
 */
final class ArchiveReadNotifications
{
    public function handle(string $recipientId): int
    {
        return DB::transaction(function () use ($recipientId): int {
            // Resolved inside handle(): the scope reads request-scoped contexts.
            $rows = app(InboxScope::class)->for($recipientId)
                ->whereNotNull('read_at')
                ->lockForUpdate()
                ->get();

            $now = now();

            foreach ($rows as $row) {
                $row->forceFill(['archived_at' => $now])->save();
            }

            $ids = array_values($rows->map(fn ($row): string => (string) $row->getKey())->all());

            DB::afterCommit(function () use ($ids, $recipientId, $now): void {
                foreach ($ids as $id) {
                    event(new NotificationArchived($id, $recipientId, $now->toIso8601String()));
                }

                if ($ids !== []) {
                    app(InboxChangeBroadcaster::class)->send($recipientId, 'archived', []);
                }
            });

            return count($ids);
        });
    }
}
