<?php

declare(strict_types=1);

namespace Konventix\Support\Data;

use Konventix\Support\Enums\MessageVisibility;
use Konventix\Support\Models\SupportRequestMessage;
use Spatie\LaravelData\Data;

/**
 * One entry of a report's thread for the token API (#683). The text sits in
 * one of two fields, so a client can tell them apart without guessing:
 * `reporterText` is written by the public (the person who filed the report) and
 * is untrusted input; `staffText` is an internal note or a reply written by
 * the organiser's side. Exactly one of them is set.
 */
final class SupportApiMessageData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly MessageVisibility $visibility,
        public readonly bool $fromReporter,
        public readonly ?string $authorUserId,
        public readonly ?string $authorApiTokenId,
        public readonly ?string $reporterText,
        public readonly ?string $staffText,
        public readonly ?string $createdAt,
    ) {}

    public static function ofModel(SupportRequestMessage $message): self
    {
        $fromReporter = $message->author_user_id === null && $message->author_api_token_id === null;

        return new self(
            id: (string) $message->getKey(),
            visibility: $message->visibility,
            fromReporter: $fromReporter,
            authorUserId: $message->author_user_id,
            authorApiTokenId: $message->author_api_token_id,
            reporterText: $fromReporter ? $message->body : null,
            staffText: $fromReporter ? null : $message->body,
            createdAt: $message->created_at?->toIso8601String(),
        );
    }
}
