<?php

declare(strict_types=1);

namespace Konventix\Messaging\Notices;

use Illuminate\Support\Collection;
use Konventix\Messaging\Data\NoticeStageRunData;
use Konventix\Messaging\Data\NoticeStateData;
use Konventix\Messaging\Data\NoticeTimelineData;
use Konventix\Messaging\Models\InboxNotification;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Messaging\Models\Notice;
use Konventix\Messaging\Models\NoticeStageRun;
use Konventix\Platform\Users\UserDirectory;

/**
 * The read side of notices for a reader (D-NTF-04, D-ESC-11): which notice
 * an inbox row belongs to, where each stands ("acknowledged by X at HH:MM",
 * or a button), and a notice's timeline. An inbox row finds its notice
 * through the delivery log's correlation key (`notice:<id>`, written by the
 * runner), so the inbox table needs no column of its own.
 *
 * Names come from Platform's `UserDirectory` (ADR-0004), never Identity.
 */
final class NoticeStates
{
    public function __construct(
        private readonly UserDirectory $directory,
        private readonly NoticeAccess $access,
        private readonly NoticeTypeRegistry $types,
    ) {}

    /**
     * The notice behind each inbox row that has one, by notification id.
     *
     * @param  iterable<InboxNotification>  $notifications
     * @return array<string, Notice>
     */
    public function noticesFor(iterable $notifications): array
    {
        $byMessage = [];

        foreach ($notifications as $notification) {
            $byMessage[$notification->message_id] = (string) $notification->getKey();
        }

        if ($byMessage === []) {
            return [];
        }

        $keys = MessageRecord::withoutBrandScope()
            ->whereIn('id', array_keys($byMessage))
            ->where('correlation_key', 'like', 'notice:%')
            ->pluck('correlation_key', 'id');

        if ($keys->isEmpty()) {
            return [];
        }

        $notices = Notice::query()
            ->whereIn('id', $keys->map(fn (mixed $key): string => substr((string) $key, strlen('notice:')))->values()->all())
            ->get()
            ->keyBy('id');

        $found = [];

        foreach ($keys as $messageId => $key) {
            $notice = $notices->get(substr((string) $key, strlen('notice:')));

            if ($notice !== null) {
                $found[$byMessage[(string) $messageId]] = $notice;
            }
        }

        return $found;
    }

    /**
     * @param  iterable<InboxNotification>  $notifications
     * @return array<string, NoticeStateData> by notification id
     */
    public function forInbox(iterable $notifications, string $readerId): array
    {
        $notices = $this->noticesFor($notifications);

        return array_map(fn (Notice $notice): NoticeStateData => $this->stateOf($notice, $readerId, $this->namesOf(collect($notices))), $notices);
    }

    public function stateFor(Notice $notice, string $readerId): NoticeStateData
    {
        return $this->stateOf($notice, $readerId, $this->namesOf(collect([$notice])));
    }

    /**
     * The timelines of a module's subject, newest first: what a module page
     * shows next to the subject (a request, an order) in `NoticeTimelineCard`.
     *
     * @return list<NoticeTimelineData>
     */
    public function timelinesOf(string $subjectType, string $subjectId, string $readerId): array
    {
        $notices = Notice::query()
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        return array_values($notices->map(fn (Notice $notice): NoticeTimelineData => $this->timelineOf($notice, $readerId))->all());
    }

    public function timelineOf(Notice $notice, string $readerId): NoticeTimelineData
    {
        /** @var Collection<int, NoticeStageRun> $runs */
        $runs = $notice->stageRuns()->get();
        $ids = [];

        foreach ($runs as $run) {
            $ids = [...$ids, ...$run->notified_user_ids, ...$run->skipped_user_ids];
        }

        if ($notice->acknowledged_by_user_id !== null) {
            $ids[] = $notice->acknowledged_by_user_id;
        }

        $names = $this->directory->namesFor(array_values(array_unique($ids)));
        $name = fn (string $id): string => $names[$id]['name'] ?? $this->deletedAccount();

        return new NoticeTimelineData(
            id: (string) $notice->getKey(),
            type: $notice->notice_type,
            typeLabel: $this->types->has($notice->notice_type) ? __($this->types->get($notice->notice_type)->label) : $notice->notice_type,
            delivery: $notice->delivery_mode,
            raisedAt: ($notice->created_at ?? now())->toIso8601String(),
            stages: array_values($runs->map(fn (NoticeStageRun $run): NoticeStageRunData => new NoticeStageRunData(
                position: $run->stage_position,
                reachedAt: $run->reached_at->toIso8601String(),
                notified: array_map($name, $run->notified_user_ids),
                skipped: array_map($name, $run->skipped_user_ids),
                onCallGap: $run->on_call_gap,
            ))->all()),
            nextStageAt: $notice->next_stage_at?->toIso8601String(),
            state: $this->stateOf($notice, $readerId, $names),
        );
    }

    /**
     * @param  array<string, array{name: string, email: string}>  $names
     */
    private function stateOf(Notice $notice, string $readerId, array $names): NoticeStateData
    {
        $by = $notice->acknowledged_by_user_id;

        return new NoticeStateData(
            id: (string) $notice->getKey(),
            acknowledgedAt: $notice->acknowledged_at?->toIso8601String(),
            acknowledgedBy: $by === null ? null : ($names[$by]['name'] ?? $this->deletedAccount()),
            canAcknowledge: $notice->acknowledged_at === null && $this->access->canAcknowledge($notice, $readerId),
        );
    }

    /**
     * @param  Collection<array-key, Notice>  $notices
     * @return array<string, array{name: string, email: string}>
     */
    private function namesOf(Collection $notices): array
    {
        $ids = array_values($notices->pluck('acknowledged_by_user_id')->filter()->map(fn (mixed $id): string => (string) $id)->unique()->all());

        return $ids === [] ? [] : $this->directory->namesFor($ids);
    }

    private function deletedAccount(): string
    {
        $label = __('Deleted account');

        return is_string($label) ? $label : 'Deleted account';
    }
}
