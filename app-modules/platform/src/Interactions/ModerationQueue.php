<?php

declare(strict_types=1);

namespace Konventix\Platform\Interactions;

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Enums\CommentState;
use Konventix\Platform\Enums\ReportState;
use Konventix\Platform\Models\InteractionComment;

/**
 * The one moderation queue (D-INT-07): reported targets — one row per
 * target, its open reports counted and their reasons collected, most
 * reported first — and pending comments, oldest first. Operator host:
 * every read names its brands. The controller turns the pages into rows.
 */
final class ModerationQueue
{
    public const string COMMENT_MODULE = InteractionComment::PLATFORM_MODULE;

    public const string COMMENT_TYPE = InteractionComment::COMMENT_TYPE;

    /** Whether a report's target is a comment (the console controller reads no model for this). */
    public static function isCommentTarget(string $module, string $type): bool
    {
        return $module === InteractionComment::PLATFORM_MODULE && $type === InteractionComment::COMMENT_TYPE;
    }

    /**
     * @param  list<string>  $brandIds
     * @return LengthAwarePaginator<int, object{brand_id: string, module: string, subject_type: string, subject_id: string, report_count: int|string, first_reported_at: string, reasons: string}>
     */
    public function reports(array $brandIds, ?string $brand, ?string $event, int $perPage): LengthAwarePaginator
    {
        return DB::table('interaction_reports')
            ->whereIn('brand_id', $brandIds)
            ->where('state', ReportState::Open->value)
            ->when($brand !== null, fn ($query) => $query->where('brand_id', $brand))
            ->when($event !== null, fn ($query) => $query->where('event_id', $event))
            ->groupBy('brand_id', 'module', 'subject_type', 'subject_id')
            ->selectRaw("brand_id, module, subject_type, subject_id, count(*) as report_count, min(created_at) as first_reported_at, string_agg(distinct reason, ',' order by reason) as reasons")
            ->orderByRaw('count(*) desc, min(created_at) asc')
            ->orderBy('subject_id')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * @param  list<string>  $brandIds
     * @return LengthAwarePaginator<int, InteractionComment>
     */
    public function pending(array $brandIds, ?string $brand, ?string $event, int $perPage): LengthAwarePaginator
    {
        return InteractionComment::withoutBrandScope()
            ->whereIn('brand_id', $brandIds)
            ->where('state', CommentState::Pending)
            ->when($brand !== null, fn ($query) => $query->where('brand_id', $brand))
            ->when($event !== null, fn ($query) => $query->where('event_id', $event))
            ->orderBy('created_at')
            ->orderBy('id')
            ->paginate($perPage)
            ->withQueryString();
    }
}
