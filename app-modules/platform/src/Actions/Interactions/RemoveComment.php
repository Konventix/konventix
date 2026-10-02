<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions\Interactions;

use Konventix\Platform\Actions\Interactions\Concerns\TransitionsComment;
use Konventix\Platform\Enums\CommentState;
use Konventix\Platform\Models\InteractionComment;

/**
 * A moderator removes a comment for good; nothing brings it back (D-INT-07).
 */
final class RemoveComment
{
    use TransitionsComment;

    public function handle(InteractionComment $comment, string $moderatorUserId): InteractionComment
    {
        return $this->transition($comment, CommentState::Removed, [CommentState::Visible, CommentState::Pending, CommentState::Hidden], $moderatorUserId);
    }
}
