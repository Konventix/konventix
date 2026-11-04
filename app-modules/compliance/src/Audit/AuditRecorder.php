<?php

declare(strict_types=1);

namespace Konventix\Compliance\Audit;

use Illuminate\Support\Facades\Auth;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Platform\Authorization\ActingClient;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\ActorType;

/**
 * The explicit half of the hybrid audit trail (decision log Round 6,
 * D-BATCH): what a module calls for an action that has no domain event to
 * subscribe to.
 *
 * Reading a participant list, streaming a CSV, downloading someone's export —
 * these are privileged and worth recording, and none of them changes state,
 * so there is nothing for the wildcard subscriber to hear. ADR-0004 pushes
 * hard towards events, and for state changes it wins; this is the residue it
 * cannot cover.
 *
 * The actor defaults to whoever is authenticated, which is right for the
 * request-time actions this exists for. A queued job passes `actorUserId`
 * explicitly or leaves it null — a job has no actor, and inventing one would
 * make the trail lie.
 *
 * Deliberately not an Action: an audit write is not a business transaction
 * and must never take part in the caller's rollback. A refused export whose
 * attempt was recorded is the correct outcome.
 */
final class AuditRecorder
{
    /**
     * @param  array<string, scalar|null>  $context
     */
    public function record(
        string $action,
        ?string $subjectId = null,
        ?string $brandId = null,
        array $context = [],
        ?string $actorUserId = null,
        ?string $actorType = null,
        ?string $actorId = null,
        ?string $onBehalfOfUserId = null,
    ): AuditLogEntry {
        // D-MCP-04: a person acting through an AI client is recorded with the client beside them.
        $context += app(ActingClient::class)->context() ?? [];

        [$type, $id, $userId, $onBehalf] = $this->actorFor($actorUserId, $actorType, $actorId, $onBehalfOfUserId);

        return AuditLogEntry::create([
            'action' => $action,
            'subject_id' => $subjectId,
            'brand_id' => $brandId,
            'context' => $context,
            'actor_user_id' => $userId,
            'actor_type' => $type,
            'actor_id' => $id,
            'on_behalf_of_user_id' => $onBehalf,
            'occurred_at' => now(),
        ]);
    }

    public function recordEntry(AuditEntry $entry): AuditLogEntry
    {
        return $this->record(
            action: $entry->action,
            subjectId: $entry->subjectId,
            brandId: $entry->brandId,
            context: $entry->context,
            actorUserId: $entry->actorUserId,
            actorType: $entry->actorType,
            actorId: $entry->actorId,
            onBehalfOfUserId: $entry->onBehalfOfUserId,
        );
    }

    /**
     * An explicit user wins (every event that names its actor today); then
     * an explicit type; then the dispatcher's ambient actor; then the
     * authenticated principal as before.
     *
     * @return array{0: string, 1: ?string, 2: ?string, 3: ?string}
     */
    private function actorFor(?string $userId, ?string $type, ?string $id, ?string $onBehalf): array
    {
        if ($userId !== null) {
            return ['user', $userId, $userId, null];
        }

        if ($type !== null) {
            return [$type, $id, $type === 'user' ? $id : null, $onBehalf];
        }

        $actor = app(ActorContext::class)->current();

        if ($actor === null && Auth::user() !== null) {
            $actor = Actor::fromPrincipal(Auth::user());
        }

        if ($actor === null) {
            return ['user', null, null, null];
        }

        return [
            $actor->type->value,
            $actor->id,
            $actor->type === ActorType::User ? $actor->id : null,
            $actor->onBehalfOfUserId(),
        ];
    }
}
