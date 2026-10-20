<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions\Interactions;

use BackedEnum;
use Illuminate\Contracts\Auth\Authenticatable;
use Konventix\Platform\Actions\Interactions\Concerns\ActsAsTheParticipant;
use Konventix\Platform\Actions\Interactions\Concerns\FilesReports;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Enums\ReportReason;
use Konventix\Platform\Interactions\Counters;
use Konventix\Platform\Interactions\InteractionRefused;
use Konventix\Platform\Interactions\Subject;
use Konventix\Platform\Models\InteractionComment;

/**
 * A report (D-INT-06) on a comment — `Report::onComment()` until step 5 (R58). At most once per person and target;
 * see `FilesReports`.
 */
final class ReportComment implements AuthorizesRows, AuthorizingAction
{
    use ActsAsTheParticipant, FilesReports;

    public function __construct(private readonly Counters $counters) {}

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->isTheParticipant($actor, $arguments[2] ?? null);
    }

    public function handle(InteractionComment $comment, Subject $subject, Authenticatable $reporter, ReportReason $reason, ?string $note): void
    {
        if (! $comment->isOn($subject->module(), $subject->typeKey(), $subject->id) || ! $subject->canInteract($reporter)) {
            throw InteractionRefused::notAllowed();
        }

        $this->fileReport($comment->brand_id, $reporter, InteractionComment::PLATFORM_MODULE, InteractionComment::COMMENT_TYPE, $comment->id, $comment->event_id, $reason, $note,
            fn () => $this->counters->recountComment($comment));
    }
}
