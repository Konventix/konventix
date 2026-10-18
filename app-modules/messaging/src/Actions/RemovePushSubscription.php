<?php

declare(strict_types=1);

namespace Konventix\Messaging\Actions;

use BackedEnum;
use Konventix\Messaging\Actions\Concerns\ChecksOwnRecipient;
use Konventix\Messaging\Models\PushSubscription;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * Removes one of a person's push devices by its endpoint (ADR-0041 point 7),
 * when they switch push off. Only the person's own rows are addressed: another
 * person's row with the same endpoint is untouched. Returns the number of
 * devices removed.
 */
final class RemovePushSubscription implements AuthorizesRows, AuthorizingAction
{
    use ChecksOwnRecipient;

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->isRecipient($actor, $arguments[0] ?? null);
    }

    public function handle(string $recipientId, string $endpoint): int
    {
        return PushSubscription::query()
            ->where('recipient_id', $recipientId)
            ->where('endpoint', $endpoint)
            ->delete();
    }
}
