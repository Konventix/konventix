<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions\Interactions;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Enums\ReportResolution;
use Konventix\Platform\Enums\ReportState;
use Konventix\Platform\Events\ReportResolved;
use Konventix\Platform\Interactions\Counters;
use Konventix\Platform\Interactions\Subjects;
use Konventix\Platform\Models\InteractionComment;
use Konventix\Platform\Models\InteractionReport;

/**
 * Closes every open report on one target in one decision (D-INT-06/07):
 * the moderator judges the target, not each press of the flag. `upheld`
 * carries the action taken — `hidden`/`removed` for a comment,
 * `subject_removed` for a subject whose type offers removal, or `none`;
 * `dismissed` always carries `none`. Runs on the operator host: every read
 * escapes `BrandScope` and names the brand.
 *
 * Order matters (controller ruling C6): the reports are closed first and the
 * module's `removeSubject()` runs last, with no recount after it (the recount
 * before it keeps a non-purging module's counter row honest). A module's
 * purge deletes the subject's reports and counter row; closing or recounting
 * after it would resolve nothing and recreate an orphan counter row.
 * Because the purge deletes the upheld reports too, the `ReportResolved`
 * audit row (moderator, report reasons, outcome, the moderator's reason) is
 * the record of a removal by moderation.
 */
final class ResolveReport
{
    public function __construct(
        private readonly Counters $counters,
        private readonly Subjects $subjects,
        private readonly HideComment $hideComment,
        private readonly RemoveComment $removeComment,
    ) {}

    public function handle(string $brandId, string $module, string $type, string $id, ReportState $decision, ReportResolution $resolution, string $moderatorUserId, ?string $reason = null): int
    {
        $isComment = $module === InteractionComment::PLATFORM_MODULE && $type === InteractionComment::COMMENT_TYPE;
        $fits = match (true) {
            $decision === ReportState::Open => false,
            $decision === ReportState::Dismissed => $resolution === ReportResolution::None,
            $isComment => in_array($resolution, [ReportResolution::Hidden, ReportResolution::Removed, ReportResolution::None], true),
            default => in_array($resolution, [ReportResolution::SubjectRemoved, ReportResolution::None], true),
        };

        if (! $fits) {
            throw new InvalidArgumentException("Resolution [{$resolution->value}] does not fit a [{$decision->value}] decision on [{$module}/{$type}].");
        }

        return DB::transaction(function () use ($brandId, $module, $type, $id, $decision, $resolution, $moderatorUserId, $reason, $isComment): int {
            $open = InteractionReport::withoutBrandScope()
                ->where('brand_id', $brandId)
                ->forTarget($module, $type, $id)
                ->where('state', ReportState::Open)
                ->lockForUpdate()
                ->get();

            if ($open->isEmpty()) {
                return 0;
            }

            InteractionReport::withoutBrandScope()->whereKey($open->modelKeys())->update([
                'state' => $decision->value,
                'resolution' => $resolution->value,
                'resolved_by_user_id' => $moderatorUserId,
                'resolved_at' => now(),
                'updated_at' => now(),
            ]);

            $comment = $isComment ? InteractionComment::withoutBrandScope()->where('brand_id', $brandId)->find($id) : null;

            if ($comment !== null) {
                $this->counters->recountComment($comment->refresh());
            } elseif (! $isComment) {
                $this->counters->recountSubject($module, $type, $id, $brandId);
            }

            match ($resolution) {
                ReportResolution::Hidden => $comment === null ? null : $this->hideComment->handle($comment, $moderatorUserId),
                ReportResolution::Removed => $comment === null ? null : $this->removeComment->handle($comment, $moderatorUserId),
                ReportResolution::None, ReportResolution::SubjectRemoved => null,
            };

            $reportReasons = array_values(array_unique($open->map(static fn (InteractionReport $report): string => $report->reason->value)->all()));
            sort($reportReasons);
            AfterCommit::dispatch(new ReportResolved($brandId, $module, $type, $id, $decision->value, $resolution->value, $moderatorUserId, $open->count(), $reason, $reportReasons));

            if ($resolution === ReportResolution::SubjectRemoved) {
                $this->subjects->forModeration($module, $type, $id, $brandId)?->type->removeSubject($id, $reason ?? __('Removed after a report.'), $moderatorUserId);
            }

            return $open->count();
        });
    }
}
