<?php

declare(strict_types=1);

namespace Konventix\Messaging\Actions;

use BackedEnum;
use Konventix\Messaging\Actions\Concerns\ChecksOwnRecipient;
use Konventix\Messaging\Data\PushSubscriptionData;
use Konventix\Messaging\Models\PushSubscription;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * Registers a browser as a push device of one person (ADR-0041 point 7) —
 * what the subscription endpoint used to write straight from its
 * controller. Rows are keyed (recipient, endpoint): re-subscribing the same
 * endpoint refreshes its keys rather than duplicating the device.
 *
 * Each row remembers the host it was made on and that host's brand (#485;
 * null brand on the admin host, where the console runs as the operator), and
 * the device key that groups the origins of one browser. The controller reads
 * those from the request and hands them over: they are request facts, not the
 * Action's to look up.
 */
final class RegisterPushSubscription implements AuthorizesRows, AuthorizingAction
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

    public function handle(string $recipientId, PushSubscriptionData $data, string $host, ?string $brandId, ?string $deviceKey): PushSubscription
    {
        return PushSubscription::query()->updateOrCreate(
            [
                'recipient_id' => $recipientId,
                'endpoint' => $data->endpoint,
            ],
            [
                'p256dh' => $data->p256dh,
                'auth' => $data->auth,
                'content_encoding' => $data->contentEncoding,
                'host' => $host,
                'brand_id' => $brandId,
                'device_key' => $deviceKey,
            ],
        );
    }
}
