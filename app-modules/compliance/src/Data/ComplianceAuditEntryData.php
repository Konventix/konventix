<?php

declare(strict_types=1);

namespace Konventix\Compliance\Data;

use Konventix\Compliance\Models\AuditLogEntry;
use Spatie\LaravelData\Data;

/**
 * One audit trail entry as the token API answers it (#740): who (a person, or
 * an API token as `actorType` `api_token` with its id), what, about whom and
 * where. Ids only: the console resolves names, a token gets the ids and asks
 * the person endpoints if it must. `context` is what the recorder wrote
 * (scalars and ids, never content).
 */
final class ComplianceAuditEntryData extends Data
{
    /** @param  array<string, mixed>  $context */
    public function __construct(
        public readonly string $id,
        public readonly string $action,
        public readonly string $actorType,
        public readonly ?string $actorId,
        public readonly ?string $actorUserId,
        public readonly ?string $onBehalfOfUserId,
        public readonly ?string $subjectId,
        public readonly ?string $brand,
        public readonly array $context,
        public readonly string $occurredAt,
    ) {}

    public static function ofModel(AuditLogEntry $entry, ?string $brandSlug): self
    {
        return new self(
            id: (string) $entry->getKey(),
            action: $entry->action,
            actorType: $entry->actor_type,
            actorId: $entry->actor_id,
            actorUserId: $entry->actor_user_id,
            onBehalfOfUserId: $entry->on_behalf_of_user_id,
            subjectId: $entry->subject_id,
            brand: $brandSlug,
            context: $entry->context ?? [],
            occurredAt: $entry->occurred_at->toIso8601String(),
        );
    }
}
