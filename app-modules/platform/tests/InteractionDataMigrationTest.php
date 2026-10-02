<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;

/**
 * D-INT-09: old rows move, counts match, a re-run changes nothing. The old
 * tables are gone after `migrate:fresh`, so each test re-creates the legacy
 * shape first — inside RefreshDatabase's transaction, which Postgres rolls
 * back DDL and all.
 */
function interactionsMigration(string $path): object
{
    return require base_path($path);
}

it('moves profile comments and their likes with matching counts, idempotently', function (): void {
    $brand = $this->withBrand();
    interactionsMigration('app-modules/community/database/migrations/2026_09_01_153000_create_community_comments_and_reactions.php')->up();
    $profile = (string) Str::ulid();
    $comment = (string) Str::ulid();
    DB::table('community_comments')->insert(['id' => $comment, 'brand_id' => $brand->getKey(), 'module' => 'community', 'entity_type' => 'profile', 'entity_id' => $profile, 'author_user_id' => (string) Str::ulid(), 'body' => 'Hi wall', 'reaction_count' => 1, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('community_reactions')->insert(['id' => (string) Str::ulid(), 'brand_id' => $brand->getKey(), 'user_id' => (string) Str::ulid(), 'module' => 'community', 'entity_type' => 'comment', 'entity_id' => $comment, 'created_at' => now()]);

    $move = interactionsMigration('app-modules/community/database/migrations/2026_10_03_120000_move_profile_comments_to_interactions.php');
    $move->up();
    $move->up();

    expect(DB::table('interaction_comments')->where('id', $comment)->first())
        ->module->toBe('community')->subject_type->toBe('profile')->subject_id->toBe($profile)->state->toBe('visible')->reaction_count->toBe(1)
        ->and(DB::table('interaction_reactions')->where('module', 'platform')->where('subject_type', 'comment')->where('subject_id', $comment)->count())->toBe(1)
        ->and(DB::table('interaction_subject_counters')->where('subject_id', $profile)->value('comment_count'))->toBe(1);
});

it('moves news comments with the state map and their likes', function (): void {
    $brand = $this->withBrand();
    // The legacy shape, inline: its create migration also creates content_entries.
    Schema::create('content_comments', function (Blueprint $table): void {
        $table->ulid('id')->primary();
        $table->ulid('brand_id');
        $table->ulid('content_entry_id');
        $table->ulid('author_user_id');
        $table->text('body');
        $table->string('state', 16)->default('pending');
        $table->ulid('moderated_by_user_id')->nullable();
        $table->timestamp('moderated_at')->nullable();
        $table->unsignedInteger('report_count')->default(0);
        $table->unsignedInteger('reaction_count')->default(0);
        $table->timestamps();
    });
    Schema::create('content_reactions', function (Blueprint $table): void {
        $table->ulid('id')->primary();
        $table->ulid('brand_id');
        $table->ulid('user_id');
        $table->string('module', 32);
        $table->string('entity_type', 32);
        $table->ulid('entity_id');
        $table->timestamp('created_at')->useCurrent();
    });
    $entry = (string) Str::ulid();
    $states = ['pending' => 'pending', 'approved' => 'visible', 'rejected' => 'removed', 'hidden' => 'hidden'];
    $ids = [];
    foreach (array_keys($states) as $old) {
        $ids[$old] = (string) Str::ulid();
        DB::table('content_comments')->insert(['id' => $ids[$old], 'brand_id' => $brand->getKey(), 'content_entry_id' => $entry, 'author_user_id' => (string) Str::ulid(), 'body' => $old, 'state' => $old, 'report_count' => 2, 'created_at' => now(), 'updated_at' => now()]);
    }
    DB::table('content_reactions')->insert(['id' => (string) Str::ulid(), 'brand_id' => $brand->getKey(), 'user_id' => (string) Str::ulid(), 'module' => 'content', 'entity_type' => 'comment', 'entity_id' => $ids['approved']]);

    $move = interactionsMigration('app-modules/content/database/migrations/2026_10_03_120200_move_news_comments_to_interactions.php');
    $move->up();
    $move->up();

    foreach ($states as $old => $new) {
        expect(DB::table('interaction_comments')->where('id', $ids[$old])->value('state'))->toBe($new);
    }

    expect(DB::table('interaction_comments')->where('subject_id', $entry)->where('module', 'content')->where('subject_type', 'entry')->count())->toBe(4)
        ->and(DB::table('interaction_reports')->count())->toBe(0)
        ->and(DB::table('interaction_reactions')->where('subject_id', $ids['approved'])->count())->toBe(1)
        ->and(DB::table('interaction_subject_counters')->where('subject_id', $entry)->value('comment_count'))->toBe(1);
});

it('moves shoutbox reports onto the message subject with the room\'s event', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $room = Room::factory()->create(['subject_id' => $eventId]); // subject_type defaults to the event subject
    $message = Message::factory()->for($room)->create();
    interactionsMigration('app-modules/community/database/migrations/2026_09_23_110300_create_community_message_reports_table.php')->up();
    DB::table('community_message_reports')->insert([
        ['id' => (string) Str::ulid(), 'brand_id' => $brand->getKey(), 'message_id' => $message->id, 'reporter_user_id' => (string) Str::ulid(), 'note' => 'Rude', 'state' => 'open', 'created_at' => now(), 'updated_at' => now()],
        ['id' => (string) Str::ulid(), 'brand_id' => $brand->getKey(), 'message_id' => $message->id, 'reporter_user_id' => (string) Str::ulid(), 'note' => null, 'state' => 'resolved', 'created_at' => now(), 'updated_at' => now()],
    ]);

    $move = interactionsMigration('app-modules/community/database/migrations/2026_10_03_120100_move_shoutbox_reports_to_interactions.php');
    $move->up();
    $move->up();

    expect(DB::table('interaction_reports')->where('module', 'community')->where('subject_type', 'message')->where('subject_id', $message->id)->orderBy('state')->get(['state', 'resolution', 'reason', 'note', 'event_id'])->map(fn ($row) => (array) $row)->all())
        ->toBe([
            ['state' => 'open', 'resolution' => null, 'reason' => 'other', 'note' => 'Rude', 'event_id' => $eventId],
            ['state' => 'upheld', 'resolution' => 'none', 'reason' => 'other', 'note' => null, 'event_id' => $eventId],
        ])
        ->and(DB::table('interaction_subject_counters')->where('subject_id', $message->id)->value('open_report_count'))->toBe(1);
});

it('discards shoutbox reports whose reporter was erased instead of aborting, and logs how many', function (): void {
    $brand = $this->withBrand();
    $room = Room::factory()->create(['subject_id' => (string) Str::ulid()]);
    $message = Message::factory()->for($room)->create();
    interactionsMigration('app-modules/community/database/migrations/2026_09_23_110300_create_community_message_reports_table.php')->up();
    // 0.18.0's shape: an erased reporter is anonymised to null.
    Schema::table('community_message_reports', function (Blueprint $table): void {
        $table->ulid('reporter_user_id')->nullable()->change();
    });
    $kept = (string) Str::ulid();
    DB::table('community_message_reports')->insert([
        ['id' => $kept, 'brand_id' => $brand->getKey(), 'message_id' => $message->id, 'reporter_user_id' => (string) Str::ulid(), 'note' => null, 'state' => 'open', 'created_at' => now(), 'updated_at' => now()],
        ['id' => (string) Str::ulid(), 'brand_id' => $brand->getKey(), 'message_id' => $message->id, 'reporter_user_id' => null, 'note' => 'Anonymised', 'state' => 'open', 'created_at' => now(), 'updated_at' => now()],
        ['id' => (string) Str::ulid(), 'brand_id' => $brand->getKey(), 'message_id' => $message->id, 'reporter_user_id' => null, 'note' => null, 'state' => 'resolved', 'created_at' => now(), 'updated_at' => now()],
    ]);
    Log::spy();

    interactionsMigration('app-modules/community/database/migrations/2026_10_03_120100_move_shoutbox_reports_to_interactions.php')->up();

    expect(DB::table('interaction_reports')->where('subject_id', $message->id)->pluck('id')->all())->toBe([$kept])
        ->and(DB::table('interaction_subject_counters')->where('subject_id', $message->id)->value('open_report_count'))->toBe(1);
    Log::shouldHaveReceived('info')->with('interactions.migrated', Mockery::on(fn (array $context): bool => $context['rows'] === 1 && $context['discarded'] === 2))->once();
});
