<?php

declare(strict_types=1);

namespace Konventix\Platform\Interactions;

use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Enums\CommentState;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\InteractionComment;
use Konventix\Platform\Users\UserDirectory;

/**
 * The read contract behind reply notifications (#413): given a comment, who
 * (if anybody) is to be told it is a reply to them, and what the notice may
 * say. Messaging may not import the interaction models, so it asks here.
 *
 * Null means tell nobody: not a visible reply; the thread root is hidden,
 * removed or its author is gone; the replier is the root's own author; the
 * replier's account is gone; or the recipient could not view the subject
 * right now (`canView` at send time, under the subject's brand). Threads are
 * one level deep, so the recipient is the root comment's author.
 */
final class ReplyNotices
{
    public const int EXCERPT = 200;

    public function __construct(private readonly Subjects $subjects) {}

    public function forComment(string $commentId): ?ReplyNotice
    {
        $reply = InteractionComment::withoutBrandScope()->find($commentId);

        if ($reply === null || $reply->parent_id === null || $reply->state !== CommentState::Visible || $reply->author_user_id === null) {
            return null;
        }

        $root = InteractionComment::withoutBrandScope()->find($reply->parent_id);

        if ($root === null || $root->state !== CommentState::Visible || $root->author_user_id === null || $root->author_user_id === $reply->author_user_id) {
            return null;
        }

        $brand = Brand::query()->find($reply->brand_id);
        $subject = $this->subjects->forModeration($reply->module, $reply->subject_type, $reply->subject_id, $reply->brand_id);
        $recipient = app('auth')->createUserProvider((string) config('auth.guards.web.provider'))?->retrieveById($root->author_user_id);
        $handle = app(UserDirectory::class)->handlesFor([$reply->author_user_id])[$reply->author_user_id] ?? null;

        if ($brand === null || $subject === null || $recipient === null || $handle === null) {
            return null;
        }

        $description = app(BrandContext::class)->withBrand($brand, function () use ($subject, $recipient): ?SubjectDescription {
            return $subject->type->exists($subject->id) && $subject->type->canView($recipient, $subject->id)
                ? $subject->describe()
                : null;
        });

        if ($description === null) {
            return null;
        }

        $body = trim($reply->body);

        return new ReplyNotice(
            recipientUserId: $root->author_user_id,
            replierUserId: $reply->author_user_id,
            brandId: $reply->brand_id,
            subjectLabel: $description->label,
            url: $description->url === null ? null : $description->url.'#comment-'.$reply->id,
            excerpt: mb_strlen($body) > self::EXCERPT ? rtrim(mb_substr($body, 0, self::EXCERPT - 1)).'…' : $body,
        );
    }
}
