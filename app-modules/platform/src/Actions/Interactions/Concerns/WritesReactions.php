<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions\Interactions\Concerns;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Platform\Enums\ReactionTarget;

/**
 * The two row writes behind the like Actions (D-INT-04). `insertOrIgnore`
 * against the unique index is the whole double-click story: two tabs pressing
 * at once produce one row and two normal answers, never a constraint violation
 * in the reader's face — and on Postgres an `ON CONFLICT DO NOTHING` does not
 * abort the surrounding transaction the way a caught violation would.
 */
trait WritesReactions
{
    private function insertReaction(string $brandId, Authenticatable $user, ReactionTarget $kind, string $module, string $type, string $id): bool
    {
        return DB::table('interaction_reactions')->insertOrIgnore([
            'id' => (string) Str::ulid(),
            'brand_id' => $brandId,
            'user_id' => (string) $user->getAuthIdentifier(),
            'target_kind' => $kind->value,
            'module' => $module,
            'subject_type' => $type,
            'subject_id' => $id,
            'created_at' => now(),
        ]) === 1;
    }

    private function deleteReaction(Authenticatable $user, string $module, string $type, string $id): bool
    {
        return DB::table('interaction_reactions')
            ->where('user_id', (string) $user->getAuthIdentifier())
            ->where('module', $module)
            ->where('subject_type', $type)
            ->where('subject_id', $id)
            ->delete() > 0;
    }
}
