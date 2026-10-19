<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Competition\Data\MatchHistoryPayload;
use Konventix\Competition\Enums\MatchHistoryKind;
use Konventix\Competition\Events\MatchHistoryRecorded;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\MatchHistoryEntry;
use Konventix\Competition\Models\MatchSlot;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;

/**
 * Appends one row to a match's history (design §8.6).
 *
 * An Action like every other write (ADR-0015) and the **only** writer of
 * `competition_match_history`, which is what makes the timeline trustworthy:
 * the mandatory note §8.4 and §8.5 attach to `disputed`, `resolved` and
 * `voided_by_correction` is checked here, so no caller can write one of those
 * rows without a reason however it reaches the table — and the only place
 * `MatchHistoryRecorded` is raised, so every row the timeline shows is
 * announced exactly once.
 *
 * Deliberately not transactional on its own. Every caller already runs inside
 * the `DB::transaction` of the write it is recording, and a history row that
 * committed while the thing it describes rolled back would be worse than no
 * row at all.
 *
 * `brand_id` comes from the match, never from ambient context (ADR-0010): the
 * desk runs on the operator host, where no brand resolves (ADR-0029).
 *
 * An inner Action (ADR-0015 step 4, R22): its outer Actions call it with
 * `->handle()`; a listener or command dispatches it as a named system actor;
 * no person may dispatch it (`SystemOnly`).
 */
final class RecordMatchHistory implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public function handle(
        CompetitionMatch $match,
        MatchHistoryKind $kind,
        ?MatchHistoryPayload $payload = null,
        ?string $actorUserId = null,
    ): MatchHistoryEntry {
        $payload ??= new MatchHistoryPayload;

        if (! $payload->satisfies($kind)) {
            throw ValidationException::withMessages([
                'note' => __('A :kind entry needs a note saying why.', ['kind' => $kind->value]),
            ]);
        }

        $entry = new MatchHistoryEntry([
            'competition_match_id' => $match->id,
            'kind' => $kind,
            'actor_user_id' => $actorUserId,
            'payload' => $payload->forStorage(),
        ]);

        $entry->forceFill(['brand_id' => $match->brand_id])->save();

        // Spec A3.4: every entry is announced, after the commit of the write
        // it describes — a rollback takes the announcement with it
        // (`.ai/rules/app-modules-src.md`). Positions from the slots now,
        // because a later correction may move an entrant.
        $positions = MatchSlot::withoutBrandScope()
            ->where('competition_match_id', $match->id)
            ->whereNotNull('entrant_id')
            ->pluck('position', 'entrant_id')
            ->map(static fn (mixed $position): int => (int) $position)
            ->all();

        $recorded = new MatchHistoryRecorded(
            matchId: $match->id,
            competitionId: $match->competition_id,
            brandId: $match->brand_id,
            entryId: $entry->id,
            kind: $kind->value,
            params: $payload->roomParams($positions),
            recordedAt: ($entry->created_at ?? now())->toIso8601String(),
        );

        DB::afterCommit(static fn () => event($recorded));

        return $entry;
    }
}
