<?php

declare(strict_types=1);

namespace Konventix\Support\Listeners;

use Illuminate\Support\Facades\DB;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Platform\Accounts\AccountMergeReport;
use Konventix\Support\Models\SupportRequest;
use Konventix\Support\Models\SupportRequestEscalation;
use Konventix\Support\Models\SupportRequestMessage;

/**
 * #285 (spec B8): the person's support requests and every reply they
 * wrote (authored content moves, operator 2026-10-05) follow an account
 * merge, so the reporter keeps reaching their threads. The assignee
 * (`assigned_to_user_id`) is the desk's and stays; so does the
 * `context.userId` snapshot taken when the request was filed. Not
 * brand-owned, ungated, inside the merge transaction. Writes this
 * module's own tables directly (ledger R8-D6).
 *
 * #464: the escalation stages' member lists and the id lists of the reached
 * stages (`notified_user_ids`, `skipped_user_ids`) name people too, so they
 * follow the merge: a stage that already lists the survivor just drops the
 * closed account's row, and a list that holds both ids keeps one. The
 * escalation groups' member lists (#495) follow the same way.
 */
final class MoveSupportDataOnAccountsMerged
{
    private const string MODULE = 'support';

    public function handle(AccountsMerged $event): void
    {
        $report = app(AccountMergeReport::class);

        $report->record(self::MODULE, 'Support requests', SupportRequest::query()
            ->where('user_id', $event->mergedUserId)
            ->update(['user_id' => $event->survivingUserId]));

        $report->record(self::MODULE, 'Support messages written', SupportRequestMessage::query()
            ->where('author_user_id', $event->mergedUserId)
            ->update(['author_user_id' => $event->survivingUserId]));

        $report->record(self::MODULE, 'Escalation stage memberships', $this->moveStageMembers($event));

        $report->record(self::MODULE, 'Escalation group memberships', $this->moveGroupMembers($event));

        $report->record(self::MODULE, 'Escalation notices', $this->moveEscalationLists($event));
    }

    private function moveStageMembers(AccountsMerged $event): int
    {
        $members = DB::table('support_escalation_stage_members');

        $moved = (clone $members)
            ->where('user_id', $event->mergedUserId)
            ->whereNotIn('stage_id', DB::table('support_escalation_stage_members')
                ->select('stage_id')
                ->where('user_id', $event->survivingUserId))
            ->update(['user_id' => $event->survivingUserId]);

        // What is left is a stage that lists both people: the survivor is
        // already a member there, so the closed account's row is redundant.
        $dropped = (clone $members)->where('user_id', $event->mergedUserId)->delete();

        return $moved + $dropped;
    }

    private function moveGroupMembers(AccountsMerged $event): int
    {
        $members = DB::table('support_escalation_group_members');

        $moved = (clone $members)
            ->where('user_id', $event->mergedUserId)
            ->whereNotIn('group_id', DB::table('support_escalation_group_members')
                ->select('group_id')
                ->where('user_id', $event->survivingUserId))
            ->update(['user_id' => $event->survivingUserId]);

        // What is left is a group that lists both people: the survivor is
        // already a member there, so the closed account's row is redundant.
        $dropped = (clone $members)->where('user_id', $event->mergedUserId)->delete();

        return $moved + $dropped;
    }

    private function moveEscalationLists(AccountsMerged $event): int
    {
        $touched = 0;

        SupportRequestEscalation::query()
            ->where(function ($query) use ($event): void {
                $query->whereJsonContains('notified_user_ids', $event->mergedUserId)
                    ->orWhereJsonContains('skipped_user_ids', $event->mergedUserId);
            })
            ->each(function (SupportRequestEscalation $row) use ($event, &$touched): void {
                $row->notified_user_ids = $this->swap($row->notified_user_ids, $event);
                $row->skipped_user_ids = $this->swap($row->skipped_user_ids, $event);
                $row->save();
                $touched++;
            });

        return $touched;
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function swap(array $ids, AccountsMerged $event): array
    {
        return array_values(array_unique(array_map(
            static fn (string $id): string => $id === $event->mergedUserId ? $event->survivingUserId : $id,
            $ids,
        )));
    }
}
