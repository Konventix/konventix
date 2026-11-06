<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions\Interactions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Konventix\Platform\Actions\Concerns\ChecksConsoleScope;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Enums\ReportResolution;
use Konventix\Platform\Enums\ReportState;
use Konventix\Platform\Events\ReportResolved;
use Konventix\Platform\Interactions\Counters;
use Konventix\Platform\Interactions\ResetsSubjectFields;
use Konventix\Platform\Interactions\Subjects;
use Konventix\Platform\Models\InteractionComment;
use Konventix\Platform\Models\InteractionReport;

/**
 * Closes every open report on one target in one decision (D-INT-06/07):
 * the moderator judges the target, not each press of the flag. `upheld`
 * carries the action taken — `hidden`/`removed` for a comment,
 * `subject_removed` for a subject whose type offers removal, `fields_reset`
 * with a non-empty choice of fields for a subject whose type offers it
 * (`ResetsSubjectFields`, #110), or `none`;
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
 * the record of a removal by moderation. A field reset, like a removal, runs
 * last, and the audit row names the fields.
 *
 * The moderator is null when an API token decides (#741): the `ReportResolved`
 * audit entry then names the token, and the subject types take a null moderator.
 * Everything the decision reaches is a database write or an Action marked
 * `DryRunSafe`, so a dry run rolls back whole and the answer is the real one.
 */
final class ResolveReport implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ModerateInteractions;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnBrand($actor, is_string($arguments[0] ?? null) ? $arguments[0] : null);
    }

    public function __construct(
        private readonly Counters $counters,
        private readonly Subjects $subjects,
        private readonly HideComment $hideComment,
        private readonly RemoveComment $removeComment,
    ) {}

    /**
     * @param  list<string>  $fields  keys of the subject's `describe()->resettable`; only with `FieldsReset`
     * @return array{closed: int, skippedFields: list<string>}
     */
    public function handle(string $brandId, string $module, string $type, string $id, ReportState $decision, ReportResolution $resolution, ?string $moderatorUserId, ?string $reason = null, array $fields = []): array
    {
        $isComment = $module === InteractionComment::PLATFORM_MODULE && $type === InteractionComment::COMMENT_TYPE;
        $fields = array_values(array_unique($fields));
        $resettable = $resolution === ReportResolution::FieldsReset && ! $isComment
            ? $this->subjects->forModeration($module, $type, $id, $brandId)
            : null;
        $fieldsFit = $resettable !== null
            && $resettable->type instanceof ResetsSubjectFields
            && $fields !== []
            && array_diff($fields, array_keys($resettable->describe()->resettable)) === [];
        $fits = match (true) {
            $decision === ReportState::Open => false,
            $resolution !== ReportResolution::FieldsReset && $fields !== [] => false,
            $decision === ReportState::Dismissed => $resolution === ReportResolution::None,
            $isComment => in_array($resolution, [ReportResolution::Hidden, ReportResolution::Removed, ReportResolution::None], true),
            $resolution === ReportResolution::FieldsReset => $fieldsFit,
            default => in_array($resolution, [ReportResolution::SubjectRemoved, ReportResolution::None], true),
        };

        if (! $fits) {
            throw new InvalidArgumentException("Resolution [{$resolution->value}] does not fit a [{$decision->value}] decision on [{$module}/{$type}].");
        }

        /** @var list<string> $skippedFields Labels the subject could not reset (out of the moderator's reach); the controller tells the moderator. */
        $skippedFields = [];
        $closed = DB::transaction(function () use (&$skippedFields, $brandId, $module, $type, $id, $decision, $resolution, $moderatorUserId, $reason, $isComment, $fields, $resettable): int {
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
                ReportResolution::None, ReportResolution::SubjectRemoved, ReportResolution::FieldsReset => null,
            };

            $reportReasons = array_values(array_unique($open->map(static fn (InteractionReport $report): string => $report->reason->value)->all()));
            sort($reportReasons);
            AfterCommit::dispatch(new ReportResolved($brandId, $module, $type, $id, $decision->value, $resolution->value, $moderatorUserId, $open->count(), $reason, $reportReasons, $fields));

            if ($resolution === ReportResolution::SubjectRemoved) {
                $this->subjects->forModeration($module, $type, $id, $brandId)?->remove($reason ?? __('Removed after a report.'), $moderatorUserId);
            }

            if ($resolution === ReportResolution::FieldsReset) {
                $skippedFields = $resettable?->resetFields($fields, $reason ?? __('Changed after a report.'), $moderatorUserId) ?? [];
            }

            return $open->count();
        });

        return ['closed' => $closed, 'skippedFields' => $skippedFields];
    }
}
