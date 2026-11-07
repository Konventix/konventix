<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions\Interactions\Concerns;

use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Enums\CommentState;
use Konventix\Platform\Events\CommentModerated;
use Konventix\Platform\Interactions\Counters;
use Konventix\Platform\Interactions\InteractionRefused;
use Konventix\Platform\Models\InteractionComment;

/**
 * One moderation verb on one comment (D-INT-07). Already in the target
 * state is a no-op — two moderators in two tabs is the ordinary race, and
 * rewriting `moderated_by` would erase who actually acted.
 */
trait TransitionsComment
{
    /**
     * @param  list<CommentState>  $from
     */
    private function transition(InteractionComment $comment, CommentState $to, array $from, ?string $moderatorUserId): InteractionComment
    {
        if ($comment->state === $to) {
            return $comment;
        }

        if (! in_array($comment->state, $from, true)) {
            throw InteractionRefused::notAvailable();
        }

        return DB::transaction(function () use ($comment, $to, $moderatorUserId): InteractionComment {
            $comment->forceFill([
                'state' => $to,
                'moderated_by_user_id' => $moderatorUserId,
                'moderated_at' => now(),
            ])->save();

            app(Counters::class)->recountSubject($comment->module, $comment->subject_type, $comment->subject_id, $comment->brand_id);

            AfterCommit::dispatch(new CommentModerated($comment->id, $comment->brand_id, $comment->module, $comment->subject_type, $comment->subject_id, $to->value, $moderatorUserId));

            return $comment;
        });
    }
}
