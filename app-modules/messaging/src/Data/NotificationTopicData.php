<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Illuminate\Support\Collection;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Models\NotificationPreference;
use Konventix\Messaging\Topics\Topic;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One notification topic on the person's settings page with its channels. A
 * topic that is not suppressible renders as always-on: a preference is a
 * choice, and security notices deliberately offer none.
 */
#[TypeScript]
final class NotificationTopicData extends Data
{
    /**
     * @param  list<NotificationChannelData>  $channels
     */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly bool $suppressible,
        public readonly array $channels,
    ) {}

    /**
     * @param  iterable<Topic>  $topics
     * @param  array<string, Collection<int, NotificationPreference>>  $disabled  the person's switched-off rows per topic key
     * @param  array<string, Collection<int, NotificationPreference>>  $enabled  the person's switched-on rows per topic key
     * @return list<array<string, mixed>>
     */
    public static function ofTopics(iterable $topics, array $disabled, array $enabled): array
    {
        $rows = [];

        foreach ($topics as $topic) {
            $channels = [];

            foreach ($topic->defaultChannels as $channel) {
                $channels[] = new NotificationChannelData(
                    $channel->value,
                    ! ($disabled[$topic->key] ?? null)
                        ?->contains(fn (NotificationPreference $p): bool => $p->channel === $channel),
                );
            }

            // An opt-in channel is on only where the person said so.
            foreach ($topic->optInChannels as $channel) {
                $channels[] = new NotificationChannelData(
                    $channel->value,
                    (bool) ($enabled[$topic->key] ?? null)
                        ?->contains(fn (NotificationPreference $p): bool => $p->channel === $channel),
                );
            }

            $rows[] = (new self($topic->key, __($topic->label), $topic->suppressible, $channels))->toArray();
        }

        return $rows;
    }
}
