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
     * Shoutbox reports move onto the `('community', 'message')` interaction
     * subject (ADR-0076, D-INT-09). The old report had no reason, so every
     * row gets `other`; states open→open, resolved→upheld (resolution
     * `none`), dismissed→dismissed. `event_id` is the room's event. Report
     * ULIDs are kept, so a second run inserts nothing.
     *
     * A report whose reporter was erased (0.18.0 anonymised it to a null
     * `reporter_user_id`) cannot move: `interaction_reports.reporter_user_id`
     * is NOT NULL and the one-report-per-person rule needs a person. Such
     * rows are discarded and counted in the log line (D-INT-09 allows it).
     */
    public function up(): void
    {
        if (! Schema::hasTable('community_message_reports')) {
            return;
        }

        DB::table('community_message_reports as r')
            ->leftJoin('community_messages as m', 'm.id', '=', 'r.message_id')
            ->leftJoin('community_rooms as room', 'room.id', '=', 'm.room_id')
            ->whereNotNull('r.reporter_user_id')
            ->orderBy('r.id')
            ->select('r.*', 'room.subject_type as room_subject_type', 'room.subject_id as room_subject_id')
            ->chunk(500, function ($rows): void {
                DB::table('interaction_reports')->insertOrIgnore($rows->map(static fn (object $row): array => [
                    'id' => $row->id,
                    'brand_id' => $row->brand_id,
                    'reporter_user_id' => $row->reporter_user_id,
                    'module' => 'community',
                    'subject_type' => 'message',
                    'subject_id' => $row->message_id,
                    'event_id' => $row->room_subject_type === 'event' ? $row->room_subject_id : null,
                    'reason' => 'other',
                    'note' => $row->note,
                    'state' => match ($row->state) {
                        'resolved' => 'upheld',
                        'dismissed' => 'dismissed',
                        default => 'open',
                    },
                    'resolution' => $row->state === 'open' ? null : 'none',
                    'resolved_by_user_id' => $row->resolved_by_user_id,
                    'resolved_at' => $row->resolved_at,
                    'created_at' => $row->created_at,
                    'updated_at' => $row->updated_at,
                ])->all());
            });

        $this->rebuildCounters();

        $missing = DB::table('community_message_reports')
            ->whereNotNull('reporter_user_id')
            ->whereNotIn('id', DB::table('interaction_reports')->select('id'))
            ->count();

        if ($missing > 0) {
            throw new RuntimeException("{$missing} shoutbox reports did not reach interaction_reports.");
        }

        $discarded = DB::table('community_message_reports')->whereNull('reporter_user_id')->count();

        Log::info('interactions.migrated', [
            'source' => 'community_message_reports',
            'rows' => DB::table('community_message_reports')->count() - $discarded,
            'discarded' => $discarded,
            'discarded_reason' => 'anonymised reporter (erased account)',
        ]);
    }

    private function rebuildCounters(): void
    {
        DB::table('interaction_reports')
            ->where('module', 'community')->where('subject_type', 'message')
            ->select('brand_id', 'subject_id', DB::raw("count(*) filter (where state = 'open') as open_reports"))
            ->groupBy('brand_id', 'subject_id')
            ->orderBy('subject_id')
            ->chunk(500, function ($rows): void {
                DB::table('interaction_subject_counters')->upsert($rows->map(static fn (object $row): array => [
                    'id' => (string) Str::ulid(),
                    'brand_id' => $row->brand_id,
                    'module' => 'community',
                    'subject_type' => 'message',
                    'subject_id' => $row->subject_id,
                    'reaction_count' => 0,
                    'comment_count' => 0,
                    'open_report_count' => $row->open_reports,
                    'created_at' => now(),
                    'updated_at' => now(),
                ])->all(), ['module', 'subject_type', 'subject_id'], ['open_report_count', 'updated_at']);
            });
    }

    public function down(): void
    {
        // One way: the old tables are dropped by the next migration.
    }
};
