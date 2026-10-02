<?php

declare(strict_types=1);

namespace Konventix\Platform\Gdpr;

use Illuminate\Support\Facades\DB;
use Konventix\Platform\Interactions\Counters;
use Konventix\Platform\Models\InteractionComment;

/**
 * The interactions half of Platform's GDPR handler (spec §3 "GDPR";
 * Compliance keys handlers by module, so Platform keeps one handler and
 * composes this part into it). A comment is a published contribution
 * others replied to: its text stays and its author becomes null — the
 * page then says "deleted account". Likes and reports are about the person
 * only and go, and every count they fed is recounted.
 */
final class InteractionsGdprPart
{
    public function __construct(private readonly Counters $counters) {}

    /**
     * @return array{comments: list<array<string, mixed>>, reactions: list<array<string, mixed>>, reports: list<array<string, mixed>>}
     */
    public function exportFor(string $userId): array
    {
        return [
            'comments' => array_values(DB::table('interaction_comments')->where('author_user_id', $userId)->orderBy('created_at')->get()
                ->map(static fn (object $row): array => [
                    'id' => $row->id, 'module' => $row->module, 'subject_type' => $row->subject_type, 'subject_id' => $row->subject_id,
                    'body' => $row->body, 'state' => $row->state, 'posted_at' => $row->created_at,
                ])->all()),
            'reactions' => array_values(DB::table('interaction_reactions')->where('user_id', $userId)->orderBy('created_at')->get()
                ->map(static fn (object $row): array => [
                    'module' => $row->module, 'subject_type' => $row->subject_type, 'subject_id' => $row->subject_id, 'created_at' => $row->created_at,
                ])->all()),
            'reports' => array_values(DB::table('interaction_reports')->where('reporter_user_id', $userId)->orderBy('created_at')->get()
                ->map(static fn (object $row): array => [
                    'module' => $row->module, 'subject_type' => $row->subject_type, 'subject_id' => $row->subject_id,
                    'reason' => $row->reason, 'note' => $row->note, 'state' => $row->state, 'created_at' => $row->created_at,
                ])->all()),
        ];
    }

    public function delete(string $userId): void
    {
        DB::transaction(function () use ($userId): void {
            DB::table('interaction_comments')->where('author_user_id', $userId)->update(['author_user_id' => null, 'updated_at' => now()]);
            // A moderation decision on somebody else's row stays a fact; the
            // erased moderator's ULID in it does not.
            DB::table('interaction_comments')->where('moderated_by_user_id', $userId)->update(['moderated_by_user_id' => null]);
            DB::table('interaction_reports')->where('resolved_by_user_id', $userId)->update(['resolved_by_user_id' => null]);

            $touched = DB::table('interaction_reactions')
                ->where('user_id', $userId)
                ->select('brand_id', 'module', 'subject_type', 'subject_id')
                ->union(DB::table('interaction_reports')->where('reporter_user_id', $userId)->select('brand_id', 'module', 'subject_type', 'subject_id'))
                ->get();

            DB::table('interaction_reactions')->where('user_id', $userId)->delete();
            DB::table('interaction_reports')->where('reporter_user_id', $userId)->delete();

            foreach ($touched as $target) {
                if ($target->module === InteractionComment::PLATFORM_MODULE && $target->subject_type === InteractionComment::COMMENT_TYPE) {
                    $comment = InteractionComment::withoutBrandScope()->whereKey($target->subject_id)->first();
                    $comment === null ?: $this->counters->recountComment($comment);
                } else {
                    $this->counters->recountSubject($target->module, $target->subject_type, $target->subject_id, $target->brand_id);
                }
            }
        });
    }
}
