<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions\Interactions;

use BackedEnum;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Actions\Interactions\Concerns\ActsAsTheParticipant;
use Konventix\Platform\Actions\Interactions\Concerns\WritesReactions;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Enums\CommentState;
use Konventix\Platform\Enums\ReactionTarget;
use Konventix\Platform\Events\ReactionChanged;
use Konventix\Platform\Interactions\Counters;
use Konventix\Platform\Interactions\InteractionRefused;
use Konventix\Platform\Interactions\Subject;
use Konventix\Platform\Models\InteractionComment;

/**
 * A like (D-INT-04), on a comment — `React::onComment()` until step 5 (R58). Reacting twice is one reaction.
 */
final class ReactToComment implements AuthorizesRows, AuthorizingAction
{
    use ActsAsTheParticipant, WritesReactions;

    public function __construct(private readonly Counters $counters) {}

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->isTheParticipant($actor, $arguments[2] ?? null);
    }

    public function handle(InteractionComment $comment, Subject $subject, Authenticatable $user): int
    {
        if (! $comment->isOn($subject->module(), $subject->typeKey(), $subject->id) || $comment->state !== CommentState::Visible || ! $subject->canInteract($user)) {
            throw InteractionRefused::notAllowed();
        }

        if ($comment->author_user_id === (string) $user->getAuthIdentifier()) {
            throw InteractionRefused::ownComment();
        }

        return DB::transaction(function () use ($comment, $user): int {
            $inserted = $this->insertReaction($comment->brand_id, $user, ReactionTarget::Comment, InteractionComment::PLATFORM_MODULE, InteractionComment::COMMENT_TYPE, $comment->id);
            $this->counters->recountComment($comment);

            if ($inserted) {
                AfterCommit::dispatch(new ReactionChanged($comment->brand_id, InteractionComment::PLATFORM_MODULE, InteractionComment::COMMENT_TYPE, $comment->id, true, $comment->reaction_count));
            }

            return $comment->reaction_count;
        });
    }
}
