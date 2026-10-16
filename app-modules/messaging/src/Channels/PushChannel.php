<?php

declare(strict_types=1);

namespace Konventix\Messaging\Channels;

use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Konventix\Messaging\Contracts\MessageChannel;
use Konventix\Messaging\Contracts\PushSender;
use Konventix\Messaging\Data\PushMessageData;
use Konventix\Messaging\Data\SendMessageData;
use Konventix\Messaging\Models\PushSubscription;
use Konventix\Messaging\Templates\RenderedMessage;
use RuntimeException;

/**
 * The web-push channel (ADR-0041 point 7, D-MSG-02): delivers the typed
 * payload — title, plain-text body, URL, tag — to every device the
 * recipient subscribed. Endpoints the push service reports gone (404/410)
 * are pruned on the spot. A recipient with no subscribed device is a
 * no-op, not a failure: "no devices" is a fact about the recipient, not
 * about delivery.
 *
 * One browser holds one endpoint per origin it subscribed on — the brand
 * site and the admin console are two (#485). Per browser the channel picks
 * the origin the message belongs to (see `targets()`), so a person gets one
 * notification per device, not one per origin.
 *
 * The send fails (and the job retries) only when every surviving endpoint
 * refused — partial delivery is delivery; a phone that is offline gets
 * the message from the push service later.
 */
final class PushChannel implements MessageChannel
{
    public function __construct(private readonly Container $container) {}

    public function send(SendMessageData $message, RenderedMessage $rendered): void
    {
        if ($message->recipientId === null) {
            // Unreachable through SendMessage (the channel requires a
            // recipient id by construction) — guarded for direct dispatch.
            throw new RuntimeException(sprintf(
                'Push envelope [%s] has no recipient id; subscriptions are per account device.',
                $message->messageId,
            ));
        }

        $subscriptions = PushSubscription::query()
            ->where('recipient_id', $message->recipientId)
            ->get();

        if ($subscriptions->isEmpty()) {
            return;
        }

        // Resolved only now: an unconfigured deployment (no VAPID keys)
        // must not fail a send that has no device to reach anyway.
        $sender = $this->container->make(PushSender::class);

        $payloadArray = $message->payload->toArray();
        $url = is_string($payloadArray['url'] ?? null) ? $payloadArray['url'] : null;
        $subscriptions = $this->targets($subscriptions, $message->brandId, $url);

        $push = new PushMessageData(
            title: $rendered->subject,
            // A web push payload is capped near 4 KB by the push services,
            // and a full-text announcement renders its whole body (#354):
            // the notification is a teaser, the URL carries the rest.
            body: Str::limit(trim(strip_tags($rendered->body)), 240),
            url: $url,
            tag: $message->topicKey,
        );

        $delivered = 0;
        $lastReason = null;

        foreach ($subscriptions as $subscription) {
            $report = $sender->send($subscription, $push);

            if ($report->expired) {
                $subscription->delete();

                continue;
            }

            if ($report->success) {
                $delivered++;
            } else {
                $lastReason = $report->reason;
            }
        }

        if ($delivered === 0 && $lastReason !== null) {
            throw new RuntimeException(sprintf(
                'Push delivery for [%s] failed on every endpoint: %s',
                $message->messageId,
                $lastReason,
            ));
        }
    }

    /**
     * Which endpoints this message goes to (#485). Endpoints of one browser
     * (same `device_key`) are one device; for each device the first of these
     * that matches wins:
     *
     * 1. the origin the message links to — a console link reaches the
     *    console's worker, a brand link that brand's;
     * 2. the brand the message was sent for;
     * 3. the console, which belongs to no brand — another brand's worker
     *    never shows this brand's message while the console can;
     * 4. every origin of that device — better twice than not at all.
     *
     * Rows without a host predate #485 and know neither origin nor device:
     * they all stay in, until the browser re-registers them.
     *
     * @param  Collection<int, PushSubscription>  $subscriptions
     * @return Collection<int, PushSubscription>
     */
    private function targets(Collection $subscriptions, string $brandId, ?string $url): Collection
    {
        $linkHost = $url === null ? null : parse_url($url, PHP_URL_HOST);
        $linkHost = is_string($linkHost) ? strtolower($linkHost) : null;

        $targets = new Collection;

        $devices = $subscriptions->groupBy(
            fn (PushSubscription $subscription): string => $subscription->host === null || $subscription->device_key === null
                ? 'single:'.$subscription->id
                : 'device:'.$subscription->device_key,
        );

        foreach ($devices as $endpoints) {
            $linked = $linkHost === null
                ? new Collection
                : $endpoints->filter(fn (PushSubscription $subscription): bool => $subscription->host === $linkHost);
            $branded = $endpoints->filter(fn (PushSubscription $subscription): bool => $subscription->brand_id === $brandId);
            $console = $endpoints->filter(fn (PushSubscription $subscription): bool => $subscription->host !== null && $subscription->brand_id === null);

            $chosen = match (true) {
                $linked->isNotEmpty() => $linked,
                $branded->isNotEmpty() => $branded,
                $console->isNotEmpty() => $console,
                default => $endpoints,
            };

            foreach ($chosen as $subscription) {
                $targets->push($subscription);
            }
        }

        return $targets;
    }
}
