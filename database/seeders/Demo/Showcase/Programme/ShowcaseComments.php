<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Programme;

use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Konventix\Identity\Models\User;
use Konventix\Platform\Actions\Interactions\PostComment;
use Konventix\Platform\Actions\Interactions\RemoveComment;
use Konventix\Platform\Actions\Interactions\ReportComment;
use Konventix\Platform\Enums\ReportReason;
use Konventix\Platform\Interactions\Subject;
use Konventix\Platform\Interactions\Subjects;
use Konventix\Platform\Models\InteractionComment;
use LogicException;

/**
 * Comments, replies, reports and removals on any interaction subject (news
 * entries, gallery images, profile walls), through Platform's interactions
 * Actions as `platform:showcase-seed`. The three places that seed comments
 * share it, so the way a subject is resolved and a moderator named is the
 * same everywhere.
 *
 * A comment is stamped with the clock the caller is under, so a past
 * event's comments read like history.
 */
final class ShowcaseComments
{
    public function __construct(private readonly Subjects $subjects) {}

    /**
     * The subject as the moderation door sees it: no viewer, the brand from
     * the stored row. A subject whose module is off or whose type is unknown
     * is a programming error here, not something to skip.
     */
    public function subject(string $module, string $type, string $id, string $brandId): Subject
    {
        return $this->subjects->forModeration($module, $type, $id, $brandId)
            ?? throw new LogicException("The interaction subject [{$module}/{$type}] is not available for the showcase brand.");
    }

    public function post(ShowcaseContext $context, Subject $subject, User $author, string $body, ?InteractionComment $replyTo = null): InteractionComment
    {
        /** @var InteractionComment */
        return $context->as('platform')->dispatch(PostComment::class, $subject, $author, $body, $replyTo);
    }

    public function remove(ShowcaseContext $context, InteractionComment $comment, User $moderator): void
    {
        $context->as('platform')->dispatch(RemoveComment::class, $comment, (string) $moderator->getKey());
    }

    public function report(ShowcaseContext $context, InteractionComment $comment, Subject $subject, User $reporter, ReportReason $reason, ?string $note = null): void
    {
        $context->as('platform')->dispatch(ReportComment::class, $comment, $subject, $reporter, $reason, $note);
    }
}
