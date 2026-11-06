<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions\Interactions;

use BackedEnum;
use Konventix\Platform\Actions\Concerns\ChecksConsoleScope;
use Konventix\Platform\Actions\Interactions\Concerns\TransitionsComment;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Enums\CommentState;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Models\InteractionComment;

/**
 * A moderator hides a comment from the page; it stays restorable (D-INT-07).
 */
final class HideComment implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleScope, TransitionsComment;

    public static function capability(): BackedEnum
    {
        return Permission::ModerateInteractions;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function handle(InteractionComment $comment, ?string $moderatorUserId): InteractionComment
    {
        return $this->transition($comment, CommentState::Hidden, [CommentState::Visible, CommentState::Pending], $moderatorUserId);
    }
}
