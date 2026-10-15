<?php

declare(strict_types=1);

namespace Konventix\Messaging\Channels;

use Illuminate\Support\Facades\Log;
use Konventix\Messaging\Contracts\MessageChannel;
use Konventix\Messaging\Data\SendMessageData;
use Konventix\Messaging\Events\NotificationReceived;
use Konventix\Messaging\Models\InboxNotification;
use Konventix\Messaging\Templates\RenderedMessage;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Realtime\BrandBroadcasting;
use RuntimeException;
use Throwable;

/**
 * The in-app channel (ADR-0041 point 6): delivery writes the inbox row —
 * title and body are the rendered template, exactly what mail would have
 * said — then pushes `notification.received` to the recipient's browser
 * over Reverb so the bell updates without a page load.
 *
 * A payload carrying a string `url` key becomes the notification's action
 * URL; everything else about the payload stays in the delivery log. A
 * digest has no such key and never gets one (Round 4 Task 27): it points at
 * several things at once, so its row's action URL stays null and the links
 * live per item inside the rendered body.
 *
 * Delivery is looked up by `message_id` before a row is written (#308): a
 * retried envelope — the queue job retries three times on any exception,
 * including one the browser push itself throws — must find the row a
 * previous attempt already wrote rather than duplicate it. The unique index
 * on `messaging_notifications.message_id` is the backstop, not the
 * mechanism; the lookup is what keeps a normal retry from ever touching it.
 */
final class InAppChannel implements MessageChannel
{
    public function send(SendMessageData $message, RenderedMessage $rendered): void
    {
        if ($message->recipientId === null) {
            // Unreachable through SendMessage (the channel requires a
            // recipient id by construction) — guarded for direct dispatch.
            throw new RuntimeException(sprintf(
                'In-app envelope [%s] has no recipient id; an inbox row needs an account to attach to.',
                $message->messageId,
            ));
        }

        $payload = $message->payload->toArray();
        $url = is_string($payload['url'] ?? null) ? $payload['url'] : null;

        // A retry of this same envelope (#308) already wrote the row; find
        // it instead of writing a second one. withoutBrandScope() because
        // the lookup is by message_id, not by ambient brand context.
        $notification = InboxNotification::withoutBrandScope()
            ->where('message_id', $message->messageId)
            ->first();

        if ($notification === null) {
            $notification = new InboxNotification([
                'recipient_id' => $message->recipientId,
                'message_id' => $message->messageId,
                'topic_key' => $message->topicKey,
                'title' => $rendered->subject,
                'body' => $rendered->body,
                'url' => $url,
            ]);
            // Brand from the envelope, not ambient context (ADR-0010): the
            // messaging queue worker delivers for every brand.
            $notification->forceFill(['brand_id' => $message->brandId])->save();
        }

        // The row *is* the delivery (ADR-0041 point 6); the Reverb push is
        // comfort. A push that throws — Reverb unreachable, a brand without
        // credentials — must not fail the job, or the retry writes the row
        // again (#308).
        //
        // Signed for the envelope's brand, not the worker's ambient one
        // (#477, ADR-0025): a message from the console, the CLI or the
        // scheduler reaches the worker with no brand, and the push then went
        // out with the boot config's empty app id (`/apps//events`, Reverb's
        // "Not found.") — or with the credentials an earlier job left behind.
        try {
            $brand = Brand::query()->find($message->brandId)
                ?? throw new RuntimeException(sprintf('Brand [%s] of in-app envelope [%s] does not exist.', $message->brandId, $message->messageId));

            app(BrandBroadcasting::class)->signedFor($brand, fn () => event(new NotificationReceived(
                notificationId: $notification->getKey(),
                recipientId: $message->recipientId,
                brandId: $message->brandId,
                topicKey: $message->topicKey,
                title: $rendered->subject,
                body: $rendered->body,
                url: $url,
                createdAt: $notification->created_at?->toIso8601String() ?? now()->toIso8601String(),
            )));
        } catch (Throwable $failure) {
            report($failure);
            Log::warning('In-app notification stored but the bell push failed.', [
                'message_id' => $message->messageId,
                'recipient_id' => $message->recipientId,
                'failure' => $failure::class,
            ]);
        }
    }
}
