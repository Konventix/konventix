<?php

declare(strict_types=1);

namespace Konventix\Messaging\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Konventix\Messaging\Contracts\NoticeSummary;
use Konventix\Messaging\Data\SendMessageRequest;
use Konventix\Messaging\Models\Notice;
use Konventix\Messaging\Notices\ChainStages;
use Konventix\Messaging\Notices\GenericNoticeSummary;
use Konventix\Messaging\Notices\NoticeDelivery;
use Konventix\Messaging\Notices\NoticeSummaryEntry;
use Konventix\Messaging\Notices\NoticeSummaryInput;
use Konventix\Messaging\Notices\NoticeTimezone;
use Konventix\Messaging\Notices\NoticeTypeRegistry;
use Konventix\Messaging\Sending\SendMessage;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;
use Throwable;

/**
 * The daily summary (D-NTF-07): for every brand and notice type with
 * entries recorded in `DailySummary` mode, at 08:00 in the brand's zone, one
 * message to the people of stage 1 of the type's chain for that brand.
 * Nothing recorded, nothing sent.
 *
 * Run hourly (`messaging:send-notice-summaries`). A group is due once its
 * brand's clock has passed 08:00 today, and it reports the entries recorded
 * before that 08:00 — so a run that missed 08:00 (the scheduler was down)
 * sends at the next hour, and an entry recorded at 08:30 waits for tomorrow.
 * The entries are claimed in the same transaction that sends (`summarised_at`
 * under row locks), so two runs never report one entry twice; the sends
 * dispatch after the commit (SendMessage), so a rollback sends nothing.
 *
 * The recipients are stage 1's people (configured or default chain, the
 * brand filter applied, on call included) who can see the type's subjects on
 * that brand (D-ESC-09). A builder that answers null (nothing worth
 * reporting) still marks its entries, so they never pile up.
 */
final class SendNoticeSummaries implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public function __construct(
        private readonly NoticeTypeRegistry $types,
        private readonly ChainStages $stages,
        private readonly NoticeTimezone $timezone,
        private readonly SendMessage $sendMessage,
    ) {}

    /**
     * @return array{summaries: int, entries: int, failed: int}
     */
    public function handle(): array
    {
        $now = CarbonImmutable::now();
        $result = ['summaries' => 0, 'entries' => 0, 'failed' => 0];

        $groups = Notice::query()
            ->where('delivery_mode', NoticeDelivery::DailySummary)
            ->whereNull('summarised_at')
            ->select(['operator_id', 'brand_id', 'notice_type'])
            ->distinct()
            ->get();

        foreach ($groups as $group) {
            $timezone = $this->timezone->for($group->brand_id);
            $until = $now->setTimezone($timezone)->setTime(8, 0);

            if ($now->lessThan($until) || ! $this->types->has($group->notice_type)) {
                continue;
            }

            try {
                $sent = DB::transaction(fn (): ?int => $this->summarise($group->operator_id, $group->brand_id, $group->notice_type, $timezone, $until));
            } catch (Throwable $exception) {
                $result['failed']++;
                Log::error('A daily notice summary failed; its entries stay for the next run.', [
                    'type' => $group->notice_type,
                    'brand_id' => $group->brand_id,
                    'reason' => $exception->getMessage(),
                ]);

                continue;
            }

            if ($sent !== null) {
                $result['summaries']++;
                $result['entries'] += $sent;
            }
        }

        return $result;
    }

    /**
     * @return int|null the number of entries reported, or null when nothing was sent
     */
    private function summarise(string $operatorId, ?string $brandId, string $typeKey, string $timezone, CarbonImmutable $until): ?int
    {
        $entries = Notice::query()
            ->where('operator_id', $operatorId)
            ->when($brandId === null, fn ($query) => $query->whereNull('brand_id'), fn ($query) => $query->where('brand_id', $brandId))
            ->where('notice_type', $typeKey)
            ->where('delivery_mode', NoticeDelivery::DailySummary)
            ->whereNull('summarised_at')
            ->where('created_at', '<', $until->utc())
            ->orderBy('created_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($entries->isEmpty()) {
            return null;
        }

        Notice::query()->whereKey($entries->modelKeys())->update(['summarised_at' => CarbonImmutable::now()]);

        $type = $this->types->get($typeKey);
        /** @var NoticeSummary $builder */
        $builder = app($type->summary ?? GenericNoticeSummary::class);
        $payload = $builder->payload(new NoticeSummaryInput(
            typeKey: $typeKey,
            operatorId: $operatorId,
            brandId: $brandId,
            timezone: $timezone,
            until: $until,
            entries: array_values($entries->map(fn (Notice $notice): NoticeSummaryEntry => new NoticeSummaryEntry(
                noticeId: (string) $notice->getKey(),
                subjectType: $notice->subject_type,
                subjectId: $notice->subject_id,
                dedupeKey: $notice->dedupe_key,
                payload: $notice->payload,
                raisedAt: $notice->created_at ?? CarbonImmutable::now(),
            ))->all()),
        ));

        if ($payload === null) {
            return null;
        }

        $sample = $entries->first();
        $messageBrandId = $this->stages->messagingBrandId($sample);
        $recipients = $this->recipients($operatorId, $brandId, $typeKey, $sample->subject_type);

        if ($messageBrandId === null || $recipients === []) {
            Log::warning('A daily notice summary reached nobody: stage 1 names nobody who can see it, or the operator has no brand.', [
                'type' => $typeKey,
                'brand_id' => $brandId,
                'entries' => $entries->count(),
            ]);

            return null;
        }

        foreach ($recipients as $userId) {
            try {
                $this->sendMessage->handle(new SendMessageRequest(
                    recipientId: $userId,
                    templateKey: $builder->templateKey(),
                    payload: $payload,
                    brandId: $messageBrandId,
                    topicKey: $type->topicKey,
                    // Already the calm form of the notice: never held again.
                    urgent: true,
                    correlationKey: sprintf('notice-summary:%s:%s', $typeKey, $until->toDateString()),
                ));
            } catch (Throwable $exception) {
                Log::warning('A daily notice summary could not be sent to one recipient.', [
                    'type' => $typeKey,
                    'user_id' => $userId,
                    'reason' => $exception->getMessage(),
                ]);
            }
        }

        return $entries->count();
    }

    /**
     * @return list<string>
     */
    private function recipients(string $operatorId, ?string $brandId, string $typeKey, string $subjectType): array
    {
        $type = $this->types->get($typeKey);
        $first = $this->stages->nextApplicable($this->stages->effective($operatorId, $type), $brandId, 0);

        if ($first === null || $this->types->subjectClassFor($subjectType) === null) {
            return [];
        }

        $people = $this->stages->resolve($first, $operatorId, $brandId, CarbonImmutable::now())->everyone();
        $viewers = $this->types->subjectFor($subjectType)->viewers($operatorId, $brandId);

        return array_values(array_intersect($people, $viewers));
    }
}
