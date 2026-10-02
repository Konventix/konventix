<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * News comments and their likes move to Platform's interactions
     * (ADR-0076, D-INT-09): module `content`, type `entry`; states
     * pending→pending, approved→visible, rejected→removed, hidden→hidden.
     * Comment ULIDs are kept, so a second run inserts nothing.
     *
     * Ruling: Content's comment reports were a counter (`report_count`)
     * without reporter rows, so there is nothing to move — they are
     * discarded (D-INT-09, release notes) and a comment that carried
     * `report_count > 0` keeps its state. Likes on anything but a comment
     * were never written and are not moved.
     */
    public function up(): void
    {
        if (! Schema::hasTable('content_comments')) {
            return;
        }

        DB::table('content_comments')->orderBy('id')->chunk(500, function ($rows): void {
            DB::table('interaction_comments')->insertOrIgnore($rows->map(static fn (object $row): array => [
                'id' => $row->id,
                'brand_id' => $row->brand_id,
                'module' => 'content',
                'subject_type' => 'entry',
                'subject_id' => $row->content_entry_id,
                'event_id' => null,
                'parent_id' => null,
                'author_user_id' => $row->author_user_id,
                'body' => $row->body,
                'state' => match ($row->state) {
                    'approved' => 'visible',
                    'rejected' => 'removed',
                    'hidden' => 'hidden',
                    default => 'pending',
                },
                'reaction_count' => 0,
                'report_count' => 0,
                'moderated_by_user_id' => $row->moderated_by_user_id,
                'moderated_at' => $row->moderated_at,
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ])->all());
        });

        if (Schema::hasTable('content_reactions')) {
            DB::table('content_reactions')->where('entity_type', 'comment')->orderBy('id')->chunk(500, function ($rows): void {
                DB::table('interaction_reactions')->insertOrIgnore($rows->map(static fn (object $row): array => [
                    'id' => (string) Str::ulid(),
                    'brand_id' => $row->brand_id,
                    'user_id' => $row->user_id,
                    'target_kind' => 'comment',
                    'module' => 'platform',
                    'subject_type' => 'comment',
                    'subject_id' => $row->entity_id,
                    'created_at' => $row->created_at,
                ])->all());
            });
        }

        // Recount each migrated comment's likes from the moved rows.
        DB::statement(<<<'SQL'
            UPDATE interaction_comments SET reaction_count = (
                SELECT count(*) FROM interaction_reactions r
                WHERE r.module = 'platform' AND r.subject_type = 'comment' AND r.subject_id = interaction_comments.id
            )
            WHERE module = 'content' AND subject_type = 'entry'
        SQL);

        $this->rebuildCounters();

        $missing = DB::table('content_comments')->whereNotIn('id', DB::table('interaction_comments')->select('id'))->count();

        if ($missing > 0) {
            throw new RuntimeException("{$missing} news comments did not reach interaction_comments.");
        }

        Log::info('interactions.migrated', [
            'source' => 'content_comments',
            'rows' => DB::table('content_comments')->count(),
            'reactions' => Schema::hasTable('content_reactions') ? DB::table('content_reactions')->where('entity_type', 'comment')->count() : 0,
            // Counter-only reports have no reporter and cannot move.
            'discarded' => DB::table('content_comments')->where('report_count', '>', 0)->count(),
        ]);
    }

    private function rebuildCounters(): void
    {
        DB::table('interaction_comments')
            ->where('module', 'content')->where('subject_type', 'entry')
            ->select('brand_id', 'subject_id', DB::raw("count(*) filter (where state = 'visible') as visible"))
            ->groupBy('brand_id', 'subject_id')
            ->orderBy('subject_id')
            ->chunk(500, function ($rows): void {
                DB::table('interaction_subject_counters')->upsert($rows->map(static fn (object $row): array => [
                    'id' => (string) Str::ulid(),
                    'brand_id' => $row->brand_id,
                    'module' => 'content',
                    'subject_type' => 'entry',
                    'subject_id' => $row->subject_id,
                    'reaction_count' => 0,
                    'comment_count' => $row->visible,
                    'open_report_count' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ])->all(), ['module', 'subject_type', 'subject_id'], ['comment_count', 'updated_at']);
            });
    }

    public function down(): void
    {
        // One way: the old tables are dropped by the next migration.
    }
};
