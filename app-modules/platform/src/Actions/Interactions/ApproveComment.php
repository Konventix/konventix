<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions\Interactions;

use Konventix\Platform\Actions\Interactions\Concerns\TransitionsComment;
use Konventix\Platform\Enums\CommentState;
use Konventix\Platform\Models\InteractionComment;

/**
 * A moderator lets a pending comment through, or restores a hidden one (D-INT-07).
 */
final class ApproveComment
{
    use TransitionsComment;

    public function handle(InteractionComment $comment, string $moderatorUserId): InteractionComment
    {
        return $this->transition($comment, CommentState::Visible, [CommentState::Pending, CommentState::Hidden], $moderatorUserId);
    }
}
