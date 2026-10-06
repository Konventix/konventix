<?php

declare(strict_types=1);

namespace Konventix\Messaging\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * Keeps the person's other tabs in step (#315): broadcast as `inbox.changed`
 * on their private user channel when notifications were archived or
 * unarchived. Ids only (none for a bulk change) — the tab refetches its feed. A browser broadcast, not
 * a module contract event (like {@see NotificationReceived}).
 */
final class InboxChanged implements ShouldBroadcastNow
{
    /**
     * @param  'archived'|'unarchived'  $change
     * @param  list<string>  $ids  empty for a bulk change
     */
    public function __construct(
        public readonly string $recipientId,
        public readonly string $change,
        public readonly array $ids,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('Konventix.Identity.Models.User.'.$this->recipientId);
    }

    public function broadcastAs(): string
    {
        return 'inbox.changed';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return ['change' => $this->change, 'ids' => $this->ids];
    }
}
