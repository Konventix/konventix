<?php

declare(strict_types=1);

namespace Konventix\Messaging\Sending;

use Konventix\Messaging\Models\MessageRecord;

/**
 * "Did this send already leave a log row?" — the idempotency guard a queued
 * mail listener asks before it calls `SendMessage` (0.24.2 A4b). A retry of
 * a job that threw after `SendMessage` had logged and dispatched would
 * otherwise write a second row and send a second mail.
 *
 * Keyed by the deterministic `correlationKey` the listener passes to
 * `SendMessage` plus the template, on the brand (index
 * `correlation_key, recipient_id` leads with the key). Reads without
 * BrandScope: a worker has no brand context.
 */
final class MessageAlreadyLogged
{
    public function handle(string $brandId, string $correlationKey, string $templateKey): bool
    {
        return MessageRecord::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('correlation_key', $correlationKey)
            ->where('template_key', $templateKey)
            ->exists();
    }
}
