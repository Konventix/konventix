<?php

declare(strict_types=1);

namespace Konventix\Compliance\Data;

use Konventix\Compliance\Models\AuditLogEntry;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One entry of the audit trail on the console's list, with the names the
 * directory could resolve for the people in it. `occurredAt` is an instant
 * with its offset (#238).
 */
#[TypeScript]
final class AuditLogRowData extends Data
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        public readonly string $id,
        public readonly string $action,
        public readonly ?string $actorUserId,
        public readonly ?string $actorName,
        public readonly ?string $actorUsername,
        public readonly ?string $onBehalfOfName,
        public readonly ?string $subjectName,
        public readonly string $actorType,
        public readonly ?string $actorId,
        public readonly ?string $onBehalfOfUserId,
        public readonly ?string $subjectId,
        public readonly ?string $brandName,
        public readonly array $context,
        public readonly string $occurredAt,
    ) {}

    /**
     * @param  array<string, array{name?: string, username?: string}>  $people  the directory's answer by account id
     * @param  array<string, string>  $brandNames  brand names by id
     */
    public static function ofEntry(AuditLogEntry $entry, array $people, array $brandNames): self
    {
        return new self(
            (string) $entry->getKey(),
            $entry->action,
            $entry->actor_user_id,
            $people[$entry->actor_user_id ?? '']['name'] ?? null,
            $people[$entry->actor_user_id ?? '']['username'] ?? null,
            $people[$entry->on_behalf_of_user_id ?? '']['name'] ?? null,
            $people[$entry->subject_id ?? '']['name'] ?? null,
            $entry->actor_type,
            $entry->actor_id,
            $entry->on_behalf_of_user_id,
            $entry->subject_id,
            $entry->brand_id === null ? null : ($brandNames[$entry->brand_id] ?? $entry->brand_id),
            $entry->context ?? [],
            $entry->occurred_at->toIso8601String(),
        );
    }
}
