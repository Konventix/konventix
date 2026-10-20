<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions\Interactions;

use BackedEnum;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Actions\Interactions\Concerns\ActsAsTheParticipant;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Enums\CommentState;
use Konventix\Platform\Interactions\Counters;
use Konventix\Platform\Interactions\InteractionRefused;
use Konventix\Platform\Interactions\Subject;
use Konventix\Platform\Models\InteractionComment;
use Konventix\Platform\Models\InteractionReaction;
use Konventix\Platform\Models\InteractionReport;

/**
 * The author takes their comment back — or the subject's owner does
 * (`HasSubjectOwner`, the profile wall's rule). A root others replied to is
 * kept as `removed` so the replies keep their thread; anything else is
 * deleted with its likes and reports.
 */
final class DeleteOwnComment implements AuthorizesRows, AuthorizingAction
{
    use ActsAsTheParticipant;

    public function __construct(private readonly Counters $counters) {}

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->isTheParticipant($actor, $arguments[2] ?? null);
    }

    public function handle(InteractionComment $comment, Subject $subject, Authenticatable $viewer): void
    {
        $viewerId = (string) $viewer->getAuthIdentifier();

        if (! $comment->isOn($subject->module(), $subject->typeKey(), $subject->id)
            || ($comment->author_user_id !== $viewerId && $subject->ownerId() !== $viewerId)) {
            throw InteractionRefused::notAllowed();
        }

        DB::transaction(function () use ($comment, $subject): void {
            if ($comment->parent_id === null && $comment->replies()->exists()) {
                $comment->forceFill(['state' => CommentState::Removed])->save();
            } else {
                foreach ([InteractionReaction::class, InteractionReport::class] as $model) {
                    $model::withoutBrandScope()
                        ->forTarget(InteractionComment::PLATFORM_MODULE, InteractionComment::COMMENT_TYPE, $comment->id)
                        ->delete();
                }

                $comment->delete();
            }

            $this->counters->recountSubject($subject->module(), $subject->typeKey(), $subject->id, $subject->brandId);
        });
    }
}
