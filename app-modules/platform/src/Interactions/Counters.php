<?php

declare(strict_types=1);

namespace Konventix\Platform\Interactions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Platform\Enums\CommentState;
use Konventix\Platform\Enums\ReportState;
use Konventix\Platform\Models\InteractionComment;

/**
 * Recounts, never increments (D-INT-04): a replayed or racing request
 * converges on the truth. Reads escape `BrandScope` — moderation runs on
 * the operator host where the scope reads nothing.
 */
final class Counters
{
    public function recountSubject(string $module, string $type, string $id, string $brandId): void
    {
        $now = now();

        DB::table('interaction_subject_counters')->upsert([[
            'id' => (string) Str::ulid(),
            'brand_id' => $brandId,
            'module' => $module,
            'subject_type' => $type,
            'subject_id' => $id,
            'reaction_count' => DB::table('interaction_reactions')->where('module', $module)->where('subject_type', $type)->where('subject_id', $id)->count(),
            'comment_count' => DB::table('interaction_comments')->where('module', $module)->where('subject_type', $type)->where('subject_id', $id)->where('state', CommentState::Visible->value)->count(),
            'open_report_count' => DB::table('interaction_reports')->where('module', $module)->where('subject_type', $type)->where('subject_id', $id)->where('state', ReportState::Open->value)->count(),
            'created_at' => $now,
            'updated_at' => $now,
        ]], ['module', 'subject_type', 'subject_id'], ['reaction_count', 'comment_count', 'open_report_count', 'updated_at']);
    }

    public function recountComment(InteractionComment $comment): void
    {
        $target = static fn (string $table) => DB::table($table)
            ->where('module', InteractionComment::PLATFORM_MODULE)
            ->where('subject_type', InteractionComment::COMMENT_TYPE)
            ->where('subject_id', $comment->id);

        $comment->forceFill([
            'reaction_count' => $target('interaction_reactions')->count(),
            'report_count' => $target('interaction_reports')->where('state', ReportState::Open->value)->count(),
        ])->save();
    }
}
