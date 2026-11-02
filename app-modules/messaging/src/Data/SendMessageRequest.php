<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Konventix\Messaging\Enums\Channel;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

/**
 * The send API every other module consumes (SPEC.md "Owns"): a recipient, a
 * template key, and a typed payload — never a free-form array (ADR-0009),
 * never an Eloquent model (ADR-0004).
 *
 * Recipient resolution: `recipientId` alone is enough for any account-backed
 * recipient — email/locale resolve from the recipient read model. The
 * explicit fields exist for two legitimate cases, not as a workaround:
 * a recipient with no account behind the address (`recipientId: null`,
 * e.g. an exhibitor's billing contact — suppression will key on the email),
 * and an address that deliberately differs from the account's (billing
 * email ≠ login email). `recipientLocale` overrides the read model the same
 * way.
 *
 * `brandId` overrides the ambient BrandContext for sends triggered outside
 * a brand request — operator-console actions, queued jobs keyed by an
 * entity that knows its own brand. Null keeps the Phase 1 behavior:
 * resolve from context.
 */
final class SendMessageRequest extends Data
{
    /**
     * @param  DataCollection<int, AttachmentData>|null  $attachments
     * @param  list<Channel>|null  $onlyChannels
     */
    public function __construct(
        public readonly ?string $recipientId,
        public readonly string $templateKey,
        public readonly Data $payload,
        public readonly ?string $recipientEmail = null,
        public readonly ?string $recipientLocale = null,
        public readonly ?string $brandId = null,
        public readonly ?DataCollection $attachments = null,
        // ADR-0041: names the declared topic whose channels and preferences
        // govern this send. Null keeps the pre-topic behavior — immediate,
        // mail only, no preference gate — so existing callers are unchanged.
        public readonly ?string $topicKey = null,
        // D-CNT-08's word: an urgent send bypasses digests and quiet hours.
        public readonly bool $urgent = false,
        // A picture the layout prints full-width between the header and
        // the body (#292) — an event's banner, resolved by the sender to an
        // absolute, publicly reachable URL. Null renders no row at all.
        public readonly ?string $heroImageUrl = null,
        public readonly ?string $heroImageAlt = null,
        // Groups the rows of one wave (#354) — `entry:<id>` for an
        // announcement — so the log can show it and the summary count it.
        // Null: not part of a wave.
        public readonly ?string $correlationKey = null,
        // Part of a fan-out (#354): the mail quota applies even when the
        // send is urgent, and only its bulk share of each window.
        public readonly bool $bulk = false,
        // Narrows the topic's channels to these (#649 AP3): a notice type set
        // to "in-app only" (D-NTF-05) keeps its topic and the recipient's
        // preferences, and leaves out every other channel. Null: the topic
        // decides alone.
        public readonly ?array $onlyChannels = null,
    ) {}
}
