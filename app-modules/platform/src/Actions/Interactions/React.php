<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions\Interactions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Enums\CommentState;
use Konventix\Platform\Enums\InteractionKind;
use Konventix\Platform\Enums\ReactionTarget;
use Konventix\Platform\Events\ReactionChanged;
use Konventix\Platform\Interactions\Counters;
use Konventix\Platform\Interactions\InteractionRefused;
use Konventix\Platform\Interactions\Subject;
use Konventix\Platform\Models\InteractionComment;

/**
 * A like (D-INT-04). `insertOrIgnore` against the unique index is the
 * whole double-click story: two tabs pressing at once produce one row and
 * two normal answers, never a constraint violation in the reader's face —
 * and on Postgres an `ON CONFLICT DO NOTHING` does not abort the
 * surrounding transaction the way a caught violation would.
 */
final class React
{
    public function __construct(private readonly Counters $counters) {}

    public function onSubject(Subject $subject, Authenticatable $user): int
    {
        if (! $subject->allows(InteractionKind::React) || ! $subject->canInteract($user)) {
            throw InteractionRefused::notAllowed();
        }

        return DB::transaction(function () use ($subject, $user): int {
            $inserted = $this->insert($subject->brandId, $user, ReactionTarget::Subject, $subject->module(), $subject->typeKey(), $subject->id);
            $this->counters->recountSubject($subject->module(), $subject->typeKey(), $subject->id, $subject->brandId);
            $count = (int) DB::table('interaction_subject_counters')->where('module', $subject->module())->where('subject_type', $subject->typeKey())->where('subject_id', $subject->id)->value('reaction_count');

            if ($inserted) {
                AfterCommit::dispatch(new ReactionChanged($subject->brandId, $subject->module(), $subject->typeKey(), $subject->id, true, $count));
            }

            return $count;
        });
    }

    public function onComment(InteractionComment $comment, Subject $subject, Authenticatable $user): int
    {
        if (! $comment->isOn($subject->module(), $subject->typeKey(), $subject->id) || $comment->state !== CommentState::Visible || ! $subject->canInteract($user)) {
            throw InteractionRefused::notAllowed();
        }

        if ($comment->author_user_id === (string) $user->getAuthIdentifier()) {
            throw InteractionRefused::ownComment();
        }

        return DB::transaction(function () use ($comment, $user): int {
            $inserted = $this->insert($comment->brand_id, $user, ReactionTarget::Comment, InteractionComment::PLATFORM_MODULE, InteractionComment::COMMENT_TYPE, $comment->id);
            $this->counters->recountComment($comment);

            if ($inserted) {
                AfterCommit::dispatch(new ReactionChanged($comment->brand_id, InteractionComment::PLATFORM_MODULE, InteractionComment::COMMENT_TYPE, $comment->id, true, $comment->reaction_count));
            }

            return $comment->reaction_count;
        });
    }

    private function insert(string $brandId, Authenticatable $user, ReactionTarget $kind, string $module, string $type, string $id): bool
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
}
