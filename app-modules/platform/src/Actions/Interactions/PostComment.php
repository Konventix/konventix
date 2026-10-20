<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions\Interactions;

use BackedEnum;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Actions\Interactions\Concerns\ActsAsTheParticipant;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Enums\CommentMode;
use Konventix\Platform\Enums\CommentState;
use Konventix\Platform\Events\CommentPosted;
use Konventix\Platform\Interactions\Counters;
use Konventix\Platform\Interactions\InteractionRefused;
use Konventix\Platform\Interactions\Subject;
use Konventix\Platform\Models\InteractionComment;

/**
 * Writes a comment or a reply (D-INT-03, D-INT-05). The subject's comment
 * mode decides the state: `open` is visible at once, `premoderated` waits in
 * the queue, `off` refuses. A reply to a reply attaches to the same thread
 * root; a reply needs a visible root on the same subject.
 */
final class PostComment implements AuthorizesRows, AuthorizingAction
{
    use ActsAsTheParticipant;

    public const int MAX_BODY = 2000;

    public function __construct(private readonly Counters $counters) {}

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->isTheParticipant($actor, $arguments[1] ?? null);
    }

    public function handle(Subject $subject, Authenticatable $author, string $body, ?InteractionComment $replyTo = null): InteractionComment
    {
        $body = trim($body);

        if ($body === '' || mb_strlen($body) > self::MAX_BODY) {
            throw InteractionRefused::bodyLength(self::MAX_BODY);
        }

        $mode = $subject->commentMode();

        if ($mode === CommentMode::Off) {
            throw InteractionRefused::commentsClosed();
        }

        if (! $subject->canInteract($author)) {
            throw InteractionRefused::notAllowed();
        }

        $parentId = null;

        if ($replyTo !== null) {
            if (! $replyTo->isOn($subject->module(), $subject->typeKey(), $subject->id)) {
                throw InteractionRefused::notAllowed();
            }

            $root = $replyTo->parent_id === null ? $replyTo : InteractionComment::query()->findOrFail($replyTo->parent_id);

            if ($root->state !== CommentState::Visible) {
                throw InteractionRefused::notAvailable();
            }

            $parentId = $root->id;
        }

        $eventId = $subject->describe()->eventId;

        return DB::transaction(function () use ($subject, $author, $body, $mode, $parentId, $eventId): InteractionComment {
            $comment = new InteractionComment([
                'module' => $subject->module(),
                'subject_type' => $subject->typeKey(),
                'subject_id' => $subject->id,
                'event_id' => $eventId,
                'parent_id' => $parentId,
                'author_user_id' => (string) $author->getAuthIdentifier(),
                'body' => $body,
            ]);
            // The subject's brand, never ambient context (ADR-0010).
            $comment->forceFill([
                'brand_id' => $subject->brandId,
                'state' => $mode === CommentMode::Premoderated ? CommentState::Pending : CommentState::Visible,
            ])->save();

            $this->counters->recountSubject($subject->module(), $subject->typeKey(), $subject->id, $subject->brandId);

            AfterCommit::dispatch(new CommentPosted(
                commentId: $comment->id,
                brandId: $subject->brandId,
                module: $subject->module(),
                subjectType: $subject->typeKey(),
                subjectId: $subject->id,
                parentId: $parentId,
                state: $comment->state->value,
            ));

            return $comment;
        });
    }
}
