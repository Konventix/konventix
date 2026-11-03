<?php

declare(strict_types=1);

namespace Konventix\Messaging\Sending;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Konventix\Messaging\Channels\ChannelMap;
use Konventix\Messaging\Channels\UndeliverableAddress;
use Konventix\Messaging\Data\SendMessageData;
use Konventix\Messaging\Data\SendMessageRequest;
use Konventix\Messaging\Digests\HoldPolicy;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Enums\MessageStatus;
use Konventix\Messaging\Events\MessageQueued;
use Konventix\Messaging\Events\MessageSuppressed;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Messaging\Mail\MailQuota;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Messaging\Models\NotificationPreference;
use Konventix\Messaging\Models\Recipient;
use Konventix\Messaging\Models\Suppression;
use Konventix\Messaging\Topics\TopicRegistry;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Imports\ImportContext;
use Konventix\Platform\Locales\LocaleResolver;
use Konventix\Platform\Models\Brand;
use RuntimeException;

/**
 * The send API every other module calls (SPEC.md "Owns"): hand it a
 * recipient, a template key and a typed payload, get delivery semantics
 * back. Nothing about *why* a message is sent lives here.
 *
 * ADR-0041 made this the fan-out point: a request naming a topic resolves
 * that topic's default channels intersected with the recipient's
 * preferences and produces one envelope — and one delivery-log row — per
 * channel. A request without a topic behaves as it always did: one
 * immediate mail envelope, no preference gate. The suppression list is
 * checked here, before dispatch; a refused channel gets a log row and
 * `MessageSuppressed`, never silence. The row is `suppressed` for a choice
 * or a suppression-list entry and `skipped` for an address that can never
 * receive mail (#354); either way `status_reason` keeps the refusal code the
 * event carries.
 *
 * A request that resolves to no address at all is still refused loudly —
 * silence is the one failure mode a messaging pipeline must not have.
 *
 * Beside the digest hold sits the mail quota (Task 14, `Mail\MailQuota`):
 * a non-urgent mail envelope whose brand has exhausted its hourly or daily
 * sending budget is written `held` with `hold_reason = mail_quota` and a
 * `hold_until` at the start of the next free window — accepted, logged,
 * never dropped — and the flush sweep releases it. In-app and push rows
 * are not mail and never wait for it; `urgent` bypasses it as it does the
 * digest window.
 *
 * A `bulk` mail (one row of a fan-out such as an announcement wave, #354)
 * never goes straight to the queue, urgent or not: it is written `held`
 * under `mail_quota`, due at once, unless the digest window holds it anyway.
 * An accept-time check cannot pace a fan-out — the counter only moves once
 * a worker has handed a mail to the transport, so every send of a wave
 * accepted within the same seconds reads the same empty counter and all of
 * them would be queued. The pacing therefore happens where the count is
 * authoritative: the every-minute flush (`FlushHeldMessages`), which
 * reserves its own releases per run and re-checks a bulk row against the
 * bulk share of each window. The cost is at most a minute's wait.
 *
 * `correlationKey` is written onto every row the request produces, so the
 * rows of one wave (`entry:<id>`) can be found together.
 */
final class SendMessage
{
    public function __construct(
        private readonly BrandContext $brandContext,
        private readonly TopicRegistry $topics,
        private readonly ChannelMap $channels,
        private readonly HoldPolicy $holds,
        private readonly MailQuota $quota,
        private readonly LocaleResolver $localeResolver,
    ) {}

    /**
     * @return list<SendMessageData> the accepted envelopes, one per channel
     *                               (suppressed channels produce no envelope)
     */
    public function handle(SendMessageRequest $request): array
    {
        $brandId = $request->brandId ?? $this->brandContext->currentOrFail()->getKey();

        $recipient = $request->recipientId === null
            ? null
            : Recipient::query()->find($request->recipientId);

        $email = $request->recipientEmail ?? $recipient?->email;
        // ADR-0068 §5: the caller's explicit locale, else the effective one
        // for this person on this brand — never the raw column, which is
        // null for everyone who follows the brand. An address-only send has
        // no person, so the brand's locale speaks.
        $locale = $request->recipientLocale ?? ($request->recipientId === null
            ? $this->localeResolver->forBrand(Brand::query()->withoutGlobalScopes()->whereKey($brandId)->first())
            : $this->localeResolver->forUserId($request->recipientId, $brandId));

        if ($email === null) {
            throw new RuntimeException(sprintf(
                'Message [%s] has no resolvable recipient address: no explicit email, and %s.',
                $request->templateKey,
                $request->recipientId === null
                    ? 'no recipient id was given'
                    : "recipient [{$request->recipientId}] is not in the read model (registered before the projection existed?)",
            ));
        }

        $envelopes = [];

        foreach ($this->channelsFor($request) as $channel) {
            $message = new SendMessageData(
                messageId: (string) Str::ulid(),
                brandId: $brandId,
                recipientId: $request->recipientId,
                recipientEmail: $email,
                recipientLocale: $locale,
                templateKey: $request->templateKey,
                payload: $request->payload,
                channel: $channel->value,
                attachments: $request->attachments,
                topicKey: $request->topicKey,
                urgent: $request->urgent,
                heroImageUrl: $request->heroImageUrl,
                heroImageAlt: $request->heroImageAlt,
            );

            $refusal = $this->refusalFor($request, $channel, $brandId, $email);

            if ($refusal !== null) {
                // An address that can never receive mail is skipped, not
                // suppressed (#354): nothing about it changes by waiting or
                // by lifting a list entry. The event is the same for both.
                $this->log(
                    $message,
                    $refusal === 'undeliverable_address' ? MessageStatus::Skipped : MessageStatus::Suppressed,
                    statusReason: $refusal,
                    correlationKey: $request->correlationKey,
                    bulk: $request->bulk,
                );

                event(new MessageSuppressed(
                    messageId: $message->messageId,
                    brandId: $brandId,
                    recipientId: $request->recipientId,
                    templateKey: $request->templateKey,
                    channel: $channel->value,
                    reasonCode: $refusal,
                ));

                continue;
            }

            // Digestable topics may hold instead of dispatching (ADR-0041
            // point 5): the row is `held` in the log — visible, never
            // swallowed — and the sweep sends or coalesces it later. The
            // message is accepted either way, so MessageQueued still fires.
            $holdUntil = $this->holds->holdUntil(
                $request,
                $request->topicKey === null ? null : $this->topics->get($request->topicKey),
                $channel,
                $brandId,
                $email,
                $recipient,
            );

            $holdReason = null;

            if ($holdUntil === null && $channel === Channel::Mail && $request->bulk) {
                // Paced by the flush, not here (class docblock): due now,
                // released within the minute as far as the bulk share allows.
                $holdUntil = CarbonImmutable::now();
                $holdReason = MailQuota::HOLD_REASON;
            } elseif ($holdUntil === null && $channel === Channel::Mail && ! $request->urgent) {
                $quotaHold = $this->quota->holdFor($this->quota->scopeFor($brandId));

                if ($quotaHold !== null) {
                    $holdUntil = $quotaHold->until;
                    $holdReason = MailQuota::HOLD_REASON;
                    $this->quota->recordHold($brandId, $quotaHold);
                }
            }

            if ($holdUntil !== null) {
                $this->log($message, MessageStatus::Held, $holdUntil, $holdReason, correlationKey: $request->correlationKey, bulk: $request->bulk);
            } else {
                $this->log($message, MessageStatus::Queued, correlationKey: $request->correlationKey, bulk: $request->bulk);

                // A caller's own write often shares the transaction this
                // call runs inside (an order placed, a registration
                // confirmed); dispatching only after it commits means a
                // rollback sends no mail for a change that never happened
                // (ADR-0041/ADR-0048's "sends dispatch afterCommit").
                SendQueuedMessage::dispatch($message)->afterCommit();
            }

            event(new MessageQueued(
                messageId: $message->messageId,
                brandId: $message->brandId,
                recipientId: $message->recipientId,
                channel: $message->channel,
                templateKey: $message->templateKey,
            ));

            $envelopes[] = $message;
        }

        return $envelopes;
    }

    /**
     * The topic decides the channels (ADR-0041): its declared defaults, plus
     * the opt-in channels the recipient enabled, minus what is structurally
     * impossible — a channel that needs an account this recipient does not
     * have, or one no driver serves yet.
     * A request may narrow that to `onlyChannels` (an in-app-only notice
     * type, #649 AP3). No topic means the pre-topic contract: exactly one
     * mail envelope.
     * Refusals (preferences, suppression list) are NOT filtered here — they
     * produce a suppressed log row and `MessageSuppressed`, never silence.
     *
     * @return list<Channel>
     */
    private function channelsFor(SendMessageRequest $request): array
    {
        if ($request->topicKey === null) {
            return [Channel::Mail];
        }

        $topic = $this->topics->get($request->topicKey);
        $channels = $topic->defaultChannels;

        if ($topic->optInChannels !== [] && $request->recipientId !== null) {
            $optedIn = NotificationPreference::query()
                ->where('recipient_id', $request->recipientId)
                ->where('topic_key', $topic->key)
                ->where('enabled', true)
                ->get()
                ->map(static fn (NotificationPreference $preference): Channel => $preference->channel)
                ->all();

            // An opt-in channel is no refusal: without a preference it simply is not
            // part of the topic for this person, so it leaves no log row.
            $channels = [...$channels, ...array_filter($topic->optInChannels, static fn (Channel $channel): bool => in_array($channel, $optedIn, true))];
        }

        return array_values(array_filter(
            $channels,
            fn (Channel $channel): bool => $this->channels->supports($channel)
                && ! ($channel->requiresRecipientId() && $request->recipientId === null)
                && ($request->onlyChannels === null || in_array($channel, $request->onlyChannels, true)),
        ));
    }

    /**
     * Why this channel must not deliver, or null to proceed: the recipient
     * opted out (only consulted for suppressible topics — a preference is
     * a choice, and security notices offer none), or the brand's
     * suppression list holds the address/recipient (checked for every
     * send — a hard bounce is a deliverability fact, not a choice).
     */
    private function refusalFor(SendMessageRequest $request, Channel $channel, string $brandId, string $email): ?string
    {
        // Spec §4.4: an import records what it would have sent and sends
        // nothing — checked before preferences and before any hold, so a
        // later FlushHeldMessages cannot release it. Resolved here, not in
        // the constructor: ImportContext is scoped per request.
        if (app(ImportContext::class)->active()) {
            return 'suppressed_import';
        }

        if ($request->topicKey !== null
            && $request->recipientId !== null
            && $this->topics->get($request->topicKey)->suppressible
            && NotificationPreference::query()
                ->where('recipient_id', $request->recipientId)
                ->where('topic_key', $request->topicKey)
                ->where('channel', $channel)
                ->where('enabled', false)
                ->exists()) {
            return 'preferences';
        }

        if (Suppression::blocks($brandId, $channel, $email, $request->recipientId)) {
            return 'suppression_list';
        }

        // A reserved-TLD address (#293) is refused on the mail channel only:
        // the in-app row and a push subscription reach the account, not the
        // address. Logged (as `skipped` since #354) so the delivery log
        // shows the attempt instead of the transport quietly eating it.
        if ($channel === Channel::Mail && UndeliverableAddress::is($email)) {
            return 'undeliverable_address';
        }

        return null;
    }

    private function log(
        SendMessageData $message,
        MessageStatus $status,
        ?CarbonImmutable $holdUntil = null,
        ?string $holdReason = null,
        ?string $statusReason = null,
        ?string $correlationKey = null,
        bool $bulk = false,
    ): void {
        $record = new MessageRecord([
            'id' => $message->messageId,
            'recipient_id' => $message->recipientId,
            'recipient_email' => $message->recipientEmail,
            'recipient_locale' => $message->recipientLocale,
            'channel' => $message->channel,
            'template_key' => $message->templateKey,
            'topic_key' => $message->topicKey,
            'status' => $status,
            'status_reason' => $statusReason,
            'payload' => $message->payload->toArray(),
            // Referenced, not inlined (AttachmentData's own docblock) — a
            // resend re-reads these from disk rather than the row carrying
            // bytes (Actions\ResendMessage).
            'attachments' => $message->attachments?->toArray(),
            'urgent' => $message->urgent,
            'bulk' => $bulk,
            'hold_until' => $holdUntil,
            'hold_reason' => $holdReason,
            'correlation_key' => $correlationKey,
            'queued_at' => now(),
        ]);
        // brand_id from the envelope, not ambient context (ADR-0010):
        // operator-console and queue-triggered sends carry their own.
        $record->forceFill(['brand_id' => $message->brandId])->save();
    }
}
