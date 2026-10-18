<?php

declare(strict_types=1);

namespace Konventix\Messaging\Actions\Concerns;

use Konventix\Messaging\Models\InboxNotification;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;

/**
 * The row half of a participant Action (ADR-0015, spec D2): the capability is
 * `Capability::Authenticated`, which only says "a signed-in person", so the
 * real rule is that the notification, device or preference belongs to that
 * person. An API token and a system actor are not participants; they are
 * refused. The controllers have already found the row through an own-row
 * Query (404 for a stranger's), so this is the second line, and what a direct
 * dispatch meets.
 */
trait ChecksOwnRecipient
{
    private function isRecipient(Actor $actor, mixed $recipientId): bool
    {
        return $actor->type === ActorType::User
            && is_string($recipientId)
            && $recipientId !== ''
            && hash_equals($actor->id, $recipientId);
    }

    private function ownsNotification(Actor $actor, mixed $notification): bool
    {
        return $notification instanceof InboxNotification
            && $this->isRecipient($actor, $notification->recipient_id);
    }
}
