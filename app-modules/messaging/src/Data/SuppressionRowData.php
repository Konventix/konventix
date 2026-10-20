<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Konventix\Messaging\Models\Suppression;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row of the Sperrliste (#562 §8.4). `bounceMessageId` is the delivery
 * of the newest bounce linked to the suppression (D32), and only for a
 * reader who may open the message log; instants are ISO 8601.
 */
#[TypeScript]
final class SuppressionRowData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $email,
        public readonly string $brandName,
        public readonly string $reasonCode,
        public readonly ?string $bounceMessageId,
        public readonly string $suppressedAt,
        public readonly ?string $liftedAt,
    ) {}

    public static function ofModel(Suppression $suppression, string $brandName, bool $canOpenMessages): self
    {
        $bounceMessageId = $suppression->getAttribute('bounce_message_id');

        return new self(
            id: (string) $suppression->getKey(),
            email: (string) $suppression->email,
            brandName: $brandName,
            reasonCode: $suppression->reason_code,
            bounceMessageId: $canOpenMessages && is_string($bounceMessageId) ? $bounceMessageId : null,
            suppressedAt: $suppression->suppressed_at->toIso8601String(),
            liftedAt: $suppression->lifted_at?->toIso8601String(),
        );
    }
}
