<?php

declare(strict_types=1);

namespace Konventix\Platform\Interactions;

use Illuminate\Support\Facades\DB;
use Konventix\Platform\Models\InteractionComment;

/**
 * Deletes every interaction on subjects that stopped existing — a deleted
 * gallery image, a swept shoutbox message, a deleted profile's wall. The
 * owning module calls it from its own delete path; plain table writes, so
 * it works from any host, a job or a command.
 */
final class SubjectPurger
{
    /**
     * @param  list<string>  $ids
     */
    public function purge(string $module, string $type, array $ids): void
    {
        if ($ids === []) {
            return;
        }

        DB::transaction(function () use ($module, $type, $ids): void {
            $commentIds = DB::table('interaction_comments')
                ->where('module', $module)->where('subject_type', $type)->whereIn('subject_id', $ids)
                ->pluck('id')->all();

            foreach (array_chunk($commentIds, 500) as $chunk) {
                foreach (['interaction_reactions', 'interaction_reports'] as $table) {
                    DB::table($table)->where('module', InteractionComment::PLATFORM_MODULE)->where('subject_type', InteractionComment::COMMENT_TYPE)->whereIn('subject_id', $chunk)->delete();
                }
            }

            // Replies go first: their FK to the root cascades anyway, but an
            // explicit order keeps the delete independent of that.
            DB::table('interaction_comments')->where('module', $module)->where('subject_type', $type)->whereIn('subject_id', $ids)->whereNotNull('parent_id')->delete();

            foreach (['interaction_comments', 'interaction_reactions', 'interaction_reports', 'interaction_subject_counters'] as $table) {
                DB::table($table)->where('module', $module)->where('subject_type', $type)->whereIn('subject_id', $ids)->delete();
            }
        });
    }
}
