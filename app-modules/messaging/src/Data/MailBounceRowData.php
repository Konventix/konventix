<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Konventix\Messaging\Models\MailBounce;
use Konventix\Platform\Data\Concerns\OfModels;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One collected bounce for the console (#562 §8.3 "Letzte Bounces", §8.5
 * panel). `suppression` is `live`, `lifted` or null (no suppression linked).
 * Read through `MailBouncesQuery` only (it selects the suppression state).
 */
#[TypeScript]
final class MailBounceRowData extends Data
{
    use OfModels;

    public function __construct(
        public readonly string $id,
        public readonly string $messageId,
        public readonly string $address,
        public readonly string $kind,
        public readonly ?string $statusCode,
        public readonly ?string $diagnostic,
        public readonly string $receivedAt,
        public readonly ?string $suppression,
    ) {}

    public static function ofModel(MailBounce $bounce): self
    {
        $found = $bounce->getAttribute('suppression_found');
        $liftedAt = $bounce->getAttribute('suppression_lifted_at');

        return new self(
            id: (string) $bounce->getKey(),
            messageId: $bounce->message_id,
            address: $bounce->address,
            kind: $bounce->kind,
            statusCode: $bounce->status_code,
            diagnostic: $bounce->diagnostic,
            receivedAt: $bounce->received_at->toIso8601String(),
            suppression: $found === null ? null : ($liftedAt === null ? 'live' : 'lifted'),
        );
    }
}
