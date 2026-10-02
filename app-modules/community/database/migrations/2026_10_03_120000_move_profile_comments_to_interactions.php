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
     * Profile-wall comments and their likes move to Platform's interactions
     * (ADR-0076, D-INT-09): module `community`, type `profile`; likes on a
     * comment become `('platform', 'comment', id)`. Comment ULIDs are kept,
     * so a second run inserts nothing (`insertOrIgnore`). The copy is
     * verified — a source comment missing in the target fails the deploy
     * instead of losing a contribution — and logged. A later migration drops
     * the old tables. Query builder only: migrations outlive model shapes.
     */
    public function up(): void
    {
        if (! Schema::hasTable('community_comments')) {
            return;
        }

        DB::table('community_comments')->orderBy('id')->chunk(500, function ($rows): void {
            DB::table('interaction_comments')->insertOrIgnore($rows->map(static fn (object $row): array => [
                'id' => $row->id,
                'brand_id' => $row->brand_id,
                'module' => 'community',
                'subject_type' => 'profile',
                'subject_id' => $row->entity_id,
                'event_id' => null,
                'parent_id' => null,
                'author_user_id' => $row->author_user_id,
                'body' => $row->body,
                'state' => 'visible',
                'reaction_count' => $row->reaction_count,
                'report_count' => 0,
                'moderated_by_user_id' => null,
                'moderated_at' => null,
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ])->all());
        });

        if (Schema::hasTable('community_reactions')) {
            DB::table('community_reactions')->where('entity_type', 'comment')->orderBy('id')->chunk(500, function ($rows): void {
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

        $this->rebuildCounters();

        $missing = DB::table('community_comments')->whereNotIn('id', DB::table('interaction_comments')->select('id'))->count();

        if ($missing > 0) {
            throw new RuntimeException("{$missing} profile comments did not reach interaction_comments.");
        }

        Log::info('interactions.migrated', [
            'source' => 'community_comments',
            'rows' => DB::table('community_comments')->count(),
            'reactions' => Schema::hasTable('community_reactions') ? DB::table('community_reactions')->where('entity_type', 'comment')->count() : 0,
            'discarded' => Schema::hasTable('community_reactions') ? DB::table('community_reactions')->where('entity_type', '!=', 'comment')->count() : 0,
        ]);
    }

    private function rebuildCounters(): void
    {
        DB::table('interaction_comments')
            ->where('module', 'community')->where('subject_type', 'profile')
            ->select('brand_id', 'subject_id', DB::raw("count(*) filter (where state = 'visible') as visible"))
            ->groupBy('brand_id', 'subject_id')
            ->orderBy('subject_id')
            ->chunk(500, function ($rows): void {
                DB::table('interaction_subject_counters')->upsert($rows->map(static fn (object $row): array => [
                    'id' => (string) Str::ulid(),
                    'brand_id' => $row->brand_id,
                    'module' => 'community',
                    'subject_type' => 'profile',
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
