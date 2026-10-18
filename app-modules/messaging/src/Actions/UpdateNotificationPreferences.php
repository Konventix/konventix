<?php

declare(strict_types=1);

namespace Konventix\Messaging\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Messaging\Actions\Concerns\ChecksOwnRecipient;
use Konventix\Messaging\Models\NotificationPreference;
use Konventix\Messaging\Topics\TopicRegistry;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * Stores a person's channel choices per topic (ADR-0041, D-MSG-05/06) —
 * what the notification-preferences page used to write straight from its
 * controller. One row per (recipient, topic, channel), updated in place.
 *
 * Unknown topics and non-suppressible ones are ignored, not errors: the
 * registry can shrink between render and submit, and a forged always-on
 * toggle must change nothing. Returns the number of rows written.
 */
final class UpdateNotificationPreferences implements AuthorizesRows, AuthorizingAction
{
    use ChecksOwnRecipient;

    public function __construct(private readonly TopicRegistry $topics) {}

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->isRecipient($actor, $arguments[0] ?? null);
    }

    /**
     * @param  list<array{topic: string, channel: string, enabled: bool|int|string}>  $preferences
     */
    public function handle(string $recipientId, array $preferences): int
    {
        return DB::transaction(function () use ($recipientId, $preferences): int {
            $written = 0;

            foreach ($preferences as $preference) {
                if (! $this->topics->has($preference['topic']) || ! $this->topics->get($preference['topic'])->suppressible) {
                    continue;
                }

                NotificationPreference::query()->updateOrCreate(
                    [
                        'recipient_id' => $recipientId,
                        'topic_key' => $preference['topic'],
                        'channel' => $preference['channel'],
                    ],
                    ['enabled' => (bool) $preference['enabled']],
                );

                $written++;
            }

            return $written;
        });
    }
}
