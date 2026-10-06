<?php

declare(strict_types=1);

namespace Konventix\Messaging\Listeners;

use Illuminate\Support\Facades\Log;
use Konventix\Messaging\Actions\SendMessage;
use Konventix\Messaging\Data\ReplyNoticeData;
use Konventix\Messaging\Data\SendMessageRequest;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Platform\Brands\BrandUrl;
use Konventix\Platform\Events\CommentModerated;
use Konventix\Platform\Events\CommentPosted;
use Konventix\Platform\Interactions\ReplyNotices;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Users\UserDirectory;
use Throwable;

/**
 * Tells a comment's author that somebody replied (#413). Two doors into the
 * same decision: a reply posted visible (`CommentPosted`) and a reply that
 * became visible later (`CommentModerated`, approved or restored). Platform's
 * `ReplyNotices` decides whether anybody is told; this class only sends.
 *
 * **Once per reply.** The send carries `correlation_key = reply:<id>` and a
 * reply whose key is already in the delivery log — sent, held or even
 * suppressed by a preference — is not sent again, so a restored comment or a
 * replayed event notifies nobody twice.
 *
 * **A failed send never fails the comment.** The event is dispatched after
 * the comment committed; a recipient the read model never heard of is a
 * warning, like Support's notices.
 */
final class NotifyAuthorOfReply
{
    public function handlePosted(CommentPosted $event): void
    {
        if ($event->parentId === null || $event->state !== 'visible') {
            return;
        }

        $this->notify($event->commentId);
    }

    public function handleModerated(CommentModerated $event): void
    {
        if ($event->state !== 'visible') {
            return;
        }

        $this->notify($event->commentId);
    }

    private function notify(string $commentId): void
    {
        try {
            $key = 'reply:'.$commentId;

            if (MessageRecord::withoutBrandScope()->where('correlation_key', $key)->exists()) {
                return;
            }

            $notice = app(ReplyNotices::class)->forComment($commentId);

            if ($notice === null) {
                return;
            }

            $brand = Brand::query()->find($notice->brandId);
            $base = $brand === null ? null : app(BrandUrl::class)->baseFor($brand);
            $handle = app(UserDirectory::class)->handlesFor([$notice->replierUserId])[$notice->replierUserId] ?? '';

            app(SendMessage::class)->handle(new SendMessageRequest(
                recipientId: $notice->recipientUserId,
                templateKey: 'messaging.comment-reply',
                payload: new ReplyNoticeData(
                    replierHandle: $handle,
                    subjectLabel: $notice->subjectLabel,
                    excerpt: $notice->excerpt,
                    // Absolute or nothing: a brand with no host has no origin a mail could resolve a path against.
                    url: $notice->url === null || $base === null ? null : $base.$notice->url,
                ),
                brandId: $notice->brandId,
                topicKey: 'interactions.replies',
                correlationKey: $key,
            ));
        } catch (Throwable $failure) {
            report($failure);
            Log::warning('A reply notification could not be sent.', ['comment_id' => $commentId, 'failure' => $failure::class]);
        }
    }
}
