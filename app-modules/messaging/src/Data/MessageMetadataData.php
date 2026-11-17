<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Enums\MessageStatus;
use Konventix\Messaging\Models\MessageRecord;
use Spatie\LaravelData\Data;

/**
 * One delivery in the token API's single-message read (#665): the row the
 * console's list shows ({@see MessageLogRowData}) plus what the detail page
 * says about the delivery itself (attempts, topic, urgency, later resends).
 *
 * Deliberately absent, though a reader of the console may see some of it:
 * subject, body, payload (the variables the mail was rendered from),
 * attachments, the provider's message id and the bounce diagnostics. A mail's
 * text must not reach an AI client (operator decision 2026-11-05), and the
 * subject is not in the console's list, so it is not metadata here.
 *
 * The recipient is as the console shows a reader of the log: the address and
 * the person's id, unmasked.
 */
final class MessageMetadataData extends Data
{
    /**
     * @param  list<MessageResendRowData>  $resends
     */
    public function __construct(
        public readonly string $id,
        public readonly string $brandName,
        public readonly string $recipientEmail,
        public readonly ?string $recipientId,
        public readonly string $templateKey,
        public readonly Channel $channel,
        public readonly MessageStatus $status,
        public readonly string $queuedAt,
        public readonly ?string $sentAt,
        public readonly ?string $failedAt,
        public readonly ?string $lastError,
        public readonly ?string $resentFromId,
        public readonly ?string $correlationKey,
        public readonly ?string $statusReason,
        public readonly int $attempts,
        public readonly ?string $topicKey,
        public readonly bool $urgent,
        public readonly array $resends,
        public readonly ?string $recipientUsername = null,
    ) {}

    /**
     * @param  list<MessageResendRowData>  $resends
     */
    public static function ofModel(MessageRecord $record, string $brandName, array $resends, ?string $recipientUsername = null): self
    {
        $row = MessageLogRowData::ofModel($record, $brandName, $recipientUsername);

        return new self(
            id: $row->id,
            brandName: $row->brandName,
            recipientEmail: $row->recipientEmail,
            recipientId: $row->recipientId,
            templateKey: $row->templateKey,
            channel: $row->channel,
            status: $row->status,
            queuedAt: $row->queuedAt,
            sentAt: $row->sentAt,
            failedAt: $row->failedAt,
            // As short as the list's: a server's words, cut at 120 characters.
            lastError: $row->lastError,
            resentFromId: $row->resentFromId,
            correlationKey: $row->correlationKey,
            statusReason: $row->statusReason,
            attempts: $record->attempts,
            topicKey: $record->topic_key,
            urgent: $record->urgent,
            resends: $resends,
            recipientUsername: $row->recipientUsername,
        );
    }
}
