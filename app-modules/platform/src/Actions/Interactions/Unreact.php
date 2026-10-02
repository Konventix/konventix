<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions\Interactions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Events\ReactionChanged;
use Konventix\Platform\Interactions\Counters;
use Konventix\Platform\Interactions\InteractionRefused;
use Konventix\Platform\Interactions\Subject;
use Konventix\Platform\Models\InteractionComment;

/**
 * Takes a like back (D-INT-04). Always allowed for something the person can
 * reach; a second press finds nothing to delete and answers the same count
 * without an event.
 */
final class Unreact
{
    public function __construct(private readonly Counters $counters) {}

    public function onSubject(Subject $subject, Authenticatable $user): int
    {
        return DB::transaction(function () use ($subject, $user): int {
            $removed = $this->delete($user, $subject->module(), $subject->typeKey(), $subject->id);
            $this->counters->recountSubject($subject->module(), $subject->typeKey(), $subject->id, $subject->brandId);
            $count = (int) DB::table('interaction_subject_counters')->where('module', $subject->module())->where('subject_type', $subject->typeKey())->where('subject_id', $subject->id)->value('reaction_count');

            if ($removed) {
                AfterCommit::dispatch(new ReactionChanged($subject->brandId, $subject->module(), $subject->typeKey(), $subject->id, false, $count));
            }

            return $count;
        });
    }

    public function onComment(InteractionComment $comment, Subject $subject, Authenticatable $user): int
    {
        if (! $comment->isOn($subject->module(), $subject->typeKey(), $subject->id)) {
            throw InteractionRefused::notAllowed();
        }

        return DB::transaction(function () use ($comment, $user): int {
            $removed = $this->delete($user, InteractionComment::PLATFORM_MODULE, InteractionComment::COMMENT_TYPE, $comment->id);
            $this->counters->recountComment($comment);

            if ($removed) {
                AfterCommit::dispatch(new ReactionChanged($comment->brand_id, InteractionComment::PLATFORM_MODULE, InteractionComment::COMMENT_TYPE, $comment->id, false, $comment->reaction_count));
            }

            return $comment->reaction_count;
        });
    }

    private function delete(Authenticatable $user, string $module, string $type, string $id): bool
    {
        return DB::table('interaction_reactions')
            ->where('user_id', (string) $user->getAuthIdentifier())
            ->where('module', $module)
            ->where('subject_type', $type)
            ->where('subject_id', $id)
            ->delete() > 0;
    }
}
