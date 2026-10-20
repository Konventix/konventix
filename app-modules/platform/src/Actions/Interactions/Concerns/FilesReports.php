<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions\Interactions\Concerns;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Data\Interactions\ReportInput;
use Konventix\Platform\Enums\ReportReason;
use Konventix\Platform\Enums\ReportState;
use Konventix\Platform\Events\ReportFiled;
use Konventix\Platform\Interactions\InteractionRefused;

/**
 * The row write behind the report Actions (D-INT-06): at most once per person
 * and target — ever, even after it was resolved; the unique index says so and
 * a second attempt is told so in words. The note is trimmed, empty becomes
 * null, and it never travels on the event (user text).
 */
trait FilesReports
{
    private function fileReport(string $brandId, Authenticatable $reporter, string $module, string $type, string $id, ?string $eventId, ReportReason $reason, ?string $note, callable $recount): void
    {
        $note = trim($note ?? '');

        if (mb_strlen($note) > ReportInput::MAX_NOTE) {
            throw InteractionRefused::noteTooLong(ReportInput::MAX_NOTE);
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
