<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Whether one channel is on for a topic, on the person's settings page.
 */
#[TypeScript]
final class NotificationChannelData extends Data
{
    public function __construct(
        public readonly string $channel,
        public readonly bool $enabled,
    ) {}
}
