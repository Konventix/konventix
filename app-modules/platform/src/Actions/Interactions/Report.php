<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions\Interactions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Enums\InteractionKind;
use Konventix\Platform\Enums\ReportReason;
use Konventix\Platform\Enums\ReportState;
use Konventix\Platform\Events\ReportFiled;
use Konventix\Platform\Interactions\Counters;
use Konventix\Platform\Interactions\InteractionRefused;
use Konventix\Platform\Interactions\Subject;
use Konventix\Platform\Models\InteractionComment;

/**
 * A report (D-INT-06): any subject or comment, at most once per person and
 * target — ever, even after it was resolved; the unique index says so and a
 * second attempt is told so in words. The note is trimmed, empty becomes
 * null, and it never travels on the event (user text).
 */
final class Report
{
    public const int MAX_NOTE = 500;

    public function __construct(private readonly Counters $counters) {}

    public function onSubject(Subject $subject, Authenticatable $reporter, ReportReason $reason, ?string $note): void
    {
        if (! $subject->allows(InteractionKind::Report) || ! $subject->canInteract($reporter)) {
            throw InteractionRefused::notAllowed();
        }

        // The owner of a subject (a profile's person) never reports it. `canInteract`
        // cannot carry this: it also gates the comments the owner may write on their
        // own wall, so the refusal lives here, on the subject's declared owner.
        if ($subject->ownerId() === (string) $reporter->getAuthIdentifier()) {
            throw InteractionRefused::notAllowed();
        }

        $this->file($subject->brandId, $reporter, $subject->module(), $subject->typeKey(), $subject->id, $subject->describe()->eventId, $reason, $note,
            fn () => $this->counters->recountSubject($subject->module(), $subject->typeKey(), $subject->id, $subject->brandId));
    }

    public function onComment(InteractionComment $comment, Subject $subject, Authenticatable $reporter, ReportReason $reason, ?string $note): void
    {
        if (! $comment->isOn($subject->module(), $subject->typeKey(), $subject->id) || ! $subject->canInteract($reporter)) {
            throw InteractionRefused::notAllowed();
        }

        $this->file($comment->brand_id, $reporter, InteractionComment::PLATFORM_MODULE, InteractionComment::COMMENT_TYPE, $comment->id, $comment->event_id, $reason, $note,
            fn () => $this->counters->recountComment($comment));
    }

    private function file(string $brandId, Authenticatable $reporter, string $module, string $type, string $id, ?string $eventId, ReportReason $reason, ?string $note, callable $recount): void
    {
        $note = trim($note ?? '');

        if (mb_strlen($note) > self::MAX_NOTE) {
            throw InteractionRefused::noteTooLong(self::MAX_NOTE);
        }

        DB::transaction(function () use ($brandId, $reporter, $module, $type, $id, $eventId, $reason, $note, $recount): void {
            $reportId = (string) Str::ulid();

            $inserted = DB::table('interaction_reports')->insertOrIgnore([
                'id' => $reportId,
                'brand_id' => $brandId,
                'reporter_user_id' => (string) $reporter->getAuthIdentifier(),
                'module' => $module,
                'subject_type' => $type,
                'subject_id' => $id,
                'event_id' => $eventId,
                'reason' => $reason->value,
                'note' => $note === '' ? null : $note,
                'state' => ReportState::Open->value,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($inserted === 0) {
                throw InteractionRefused::alreadyReported();
            }

            $recount();

            AfterCommit::dispatch(new ReportFiled($reportId, $brandId, $module, $type, $id, $reason->value));
        });
    }
}
