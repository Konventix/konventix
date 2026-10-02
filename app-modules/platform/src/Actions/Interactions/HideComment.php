<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions\Interactions;

use Konventix\Platform\Actions\Interactions\Concerns\TransitionsComment;
use Konventix\Platform\Enums\CommentState;
use Konventix\Platform\Models\InteractionComment;

/**
 * A moderator hides a comment from the page; it stays restorable (D-INT-07).
 */
final class HideComment
{
    use TransitionsComment;

    public function handle(InteractionComment $comment, string $moderatorUserId): InteractionComment
    {
        return $this->transition($comment, CommentState::Hidden, [CommentState::Visible, CommentState::Pending], $moderatorUserId);
    }
}
