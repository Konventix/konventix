<?php

declare(strict_types=1);

namespace Konventix\Messaging\Notices;

use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Konventix\Messaging\Data\ArrayPayloadData;
use Konventix\Messaging\Data\SendMessageRequest;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Events\NoticeStageReached;
use Konventix\Messaging\Models\Notice;
use Konventix\Messaging\Models\NoticeStageRun;
use Konventix\Messaging\Sending\SendMessage;
use Throwable;

/**
 * Moves one notice to its next stage (D-NTF-01; Support's
 * `EscalateSupportRequest`, generalised), idempotently. Not an Action: the
 * system-only `RaiseNotice` and `AdvanceNotice` are the dispatcher's entries,
 * and both run this.
 *
 * Everything that decides happens in one transaction with the notice row
 * locked and **re-read under the lock**: a tick that loaded the notice at
 * 09:58 and runs at 10:00 sees the acknowledgement somebody made at 09:59,
 * and two ticks for the same stage take turns instead of both sending. The
 * unique `(notice, stage_position)` row is the idempotency key (D-ESC-10); a
 * unique violation that still slips through means the other writer won.
 *
 * Every stage, stage 1 included, stops at a reaction (D-ESC-05): an
 * acknowledgement (D-NTF-04), or the subject's own (`NoticeSubject::
 * hasReaction()`). The stage's people are resolved when it fires (D-ESC-02),
 * anyone notified at an earlier stage is left out (D-ESC-10), and the
 * subject's viewers are the guard (D-ESC-09): a member who cannot see the
 * subject is skipped and recorded, and the stage still counts. A stage with
 * nobody left is recorded, warned about once and still counts — the chain
 * goes on, because a stale member must not silence it.
 *
 * A stage that names the on-call roster and finds nobody on call
 * (D-NTF-11) is recorded as a gap, and the next stage follows at once: its
 * delay is dropped, its night pause still holds. A notice raised "in-app
 * only" (D-NTF-05) reaches stage 1 on the in-app channel and stops there.
 *
 * The payload is built inside the transaction, so a failure before the
 * commit rolls the stage back; the clock is then re-armed for a minute from
 * now (never before a delayed stage 1 is due) so the tick retries it, and
 * the failure is rethrown to the caller. After the commit the audit event
 * goes first, then the sends; each is guarded on its own and a failure is
 * logged and not retried — one hard-bounced address costs nobody else their
 * notice. Scoped bindings are resolved at call time, never held.
 */
final class NoticeStageRunner
{
    /** A gap can chain into the next stage at once; a chain has at most this many. */
    private const int MAX_FOLLOW_ON = ChainLimits::MAX_STAGES;

    public function __construct(
        private readonly NoticeTypeRegistry $types,
        private readonly ChainStages $stages,
        private readonly SendMessage $sendMessage,
        private readonly NoticeTimezone $timezone,
        private readonly NoticeLinks $links,
    ) {}

    /**
     * When the notice's first applicable stage is due, counted from its
     * raise (D-ESC-03, "ab Eingang"), or null when the chain has none for it.
     */
    public function firstDueAt(Notice $notice): ?CarbonImmutable
    {
        if (! $this->types->has($notice->notice_type)) {
            return null;
        }

        $chain = $this->stages->effective($notice->operator_id, $this->types->get($notice->notice_type));
        $first = $this->stages->nextApplicable($chain, $notice->brand_id, 0);

        return $first === null ? null : NoticeClock::dueAt(
            $notice->created_at ?? CarbonImmutable::now(),
            $first->delayMinutes,
            $first->pauseAtNight,
            $this->timezone->for($notice->brand_id),
        );
    }

    /**
     * The next applicable stage of this notice, now. Returns the stage run it
     * wrote (the first one when a roster gap carried on into the next), or
     * null when nothing was due or allowed.
     *
     * @throws Throwable when the stage could not be committed; the clock is re-armed first
     */
    public function advance(Notice $notice): ?NoticeStageRun
    {
        $first = null;

        for ($step = 0; $step < self::MAX_FOLLOW_ON; $step++) {
            [$run, $followsAtOnce] = $this->advanceOnce($notice);

            $first ??= $run;

            if ($run === null || ! $followsAtOnce) {
                break;
            }
        }

        return $first;
    }

    /**
     * @return array{0: NoticeStageRun|null, 1: bool}
     */
    private function advanceOnce(Notice $notice): array
    {
        try {
            $outcome = DB::transaction(fn (): ?array => $this->reach($notice));
        } catch (UniqueConstraintViolationException) {
            return [null, false];
        } catch (Throwable $exception) {
            $this->armRetry($notice);

            throw $exception;
        }

        if ($outcome === null) {
            return [null, false];
        }

        /** @var NoticeStageRun $run */
        /** @var Notice $locked */
        [$run, $locked, $type, $messageBrandId, $payload, $inAppOnly, $targeted] = $outcome;

        if ($run->notified_user_ids === []) {
            Log::warning('A notice reached nobody at this stage: no target, nobody who can see it, or nobody on call.', [
                'notice_id' => (string) $locked->getKey(),
                'type' => $locked->notice_type,
                'brand_id' => $locked->brand_id,
                'stage' => $run->stage_position,
                'targets' => $targeted,
                'on_call_gap' => $run->on_call_gap,
            ]);
        }

        $this->announce($run, $locked);

        foreach ($run->notified_user_ids as $userId) {
            try {
                $this->sendMessage->handle(new SendMessageRequest(
                    recipientId: $userId,
                    templateKey: $type->templateKey,
                    // D-NTF-04: a type that keeps its subject's own
                    // reactions offers no acknowledgement, so its mail
                    // carries no link.
                    payload: new ArrayPayloadData($type->acknowledgeable ? [
                        ...$payload,
                        'acknowledgeUrl' => $this->links->acknowledgeUrl($locked, $userId, $messageBrandId),
                    ] : $payload),
                    brandId: $messageBrandId,
                    topicKey: $type->topicKey,
                    // The topic may be digestable for calmer sends; a stage
                    // notice is not one of them (D-ESC-07). The night pause
                    // already decided *when* the stage fires.
                    urgent: true,
                    correlationKey: self::correlationKey($locked),
                    onlyChannels: $inAppOnly ? [Channel::InApp] : null,
                ));
            } catch (Throwable $exception) {
                Log::warning('A notice could not be sent to one recipient.', [
                    'notice_id' => (string) $locked->getKey(),
                    'user_id' => $userId,
                    'reason' => $exception->getMessage(),
                ]);
            }
        }

        $followsAtOnce = $run->on_call_gap
            && $locked->next_stage_at !== null
            && $locked->next_stage_at->lessThanOrEqualTo(CarbonImmutable::now());

        return [$run, $followsAtOnce];
    }

    /**
     * The delivery log's correlation key of every message a notice sends:
     * the inbox finds the notice behind an in-app row through it.
     */
    public static function correlationKey(Notice $notice): string
    {
        return 'notice:'.$notice->getKey();
    }

    /**
     * @return array{0: NoticeStageRun, 1: Notice, 2: NoticeType, 3: string, 4: array<string, mixed>, 5: bool, 6: int}|null
     */
    private function reach(Notice $notice): ?array
    {
        /** @var Notice|null $locked */
        $locked = Notice::query()->whereKey($notice->getKey())->lockForUpdate()->first();

        if ($locked === null) {
            return null;
        }

        if ($locked->isAcknowledged()) {
            $this->clearClock($locked);

            return null;
        }

        if (! $this->types->has($locked->notice_type) || $this->types->subjectClassFor($locked->subject_type) === null) {
            // A type or subject nobody registers any more (a module removed):
            // retrying every minute would only repeat this line.
            $this->clearClock($locked);
            Log::error('A notice names a type or subject that is not registered; its chain stops.', [
                'notice_id' => (string) $locked->getKey(),
                'type' => $locked->notice_type,
                'subject_type' => $locked->subject_type,
            ]);

            return null;
        }

        $type = $this->types->get($locked->notice_type);
        $inAppOnly = $locked->delivery_mode === NoticeDelivery::InAppOnly;
        $chain = $this->stages->effective($locked->operator_id, $type);
        $stage = ($inAppOnly && $locked->stage_reached > 0)
            ? null
            : $this->stages->nextApplicable($chain, $locked->brand_id, $locked->stage_reached);

        if ($stage === null) {
            $this->clearClock($locked);

            if ($locked->stage_reached === 0) {
                Log::warning('A notice reached nobody: its chain has no stage for it.', [
                    'notice_id' => (string) $locked->getKey(),
                    'type' => $locked->notice_type,
                    'brand_id' => $locked->brand_id,
                ]);
            }

            return null;
        }

        $alreadyReached = NoticeStageRun::query()
            ->where('notice_id', $locked->getKey())
            ->where('stage_position', $stage->position)
            ->exists();

        if ($alreadyReached) {
            return null;
        }

        $subject = $this->types->subjectFor($locked->subject_type);
        $ref = self::subjectRef($locked);

        if ($subject->hasReaction($ref)) {
            $this->clearClock($locked);

            return null;
        }

        // A clock armed too early (a failed raise retries a minute later)
        // must not page people before a delayed stage 1 is due: re-arm it.
        if (! $inAppOnly && $locked->stage_reached === 0 && $this->rearmedForLaterDue($locked)) {
            return null;
        }

        $messageBrandId = $this->stages->messagingBrandId($locked);

        if ($messageBrandId === null) {
            $this->clearClock($locked);
            Log::warning('A notice reached nobody: its operator has no brand to send on.', [
                'notice_id' => (string) $locked->getKey(),
                'type' => $locked->notice_type,
            ]);

            return null;
        }

        $now = CarbonImmutable::now();
        $resolved = $this->stages->resolve($stage, $locked->operator_id, $locked->brand_id, $now);
        $candidates = array_values(array_diff($resolved->everyone(), $this->notifiedEarlier($locked)));
        $viewers = $subject->viewers($locked->operator_id, $locked->brand_id);
        $notified = array_values(array_intersect($candidates, $viewers));
        $skipped = array_values(array_diff($candidates, $viewers));
        $gap = $resolved->includesOnCall && $resolved->onCallUserIds === [] && $notified === [];

        // Built before anything is written: a payload that cannot be built
        // rolls the whole stage back, so a later tick can retry it.
        $payload = $subject->payload($ref)?->toArray() ?? $locked->payload;

        $run = NoticeStageRun::query()->create([
            'notice_id' => $locked->getKey(),
            'stage_position' => $stage->position,
            'notified_user_ids' => $notified,
            'skipped_user_ids' => $skipped,
            'on_call_gap' => $gap,
            'reached_at' => $now,
        ]);

        $next = $inAppOnly ? null : $this->stages->nextApplicable($chain, $locked->brand_id, $stage->position);

        $locked->forceFill([
            'stage_reached' => max($locked->stage_reached, $stage->position),
            'next_stage_at' => $next === null ? null : NoticeClock::dueAt(
                $now,
                // D-NTF-11: after a roster gap the next stage follows at once.
                $gap ? 0 : $next->delayMinutes,
                $next->pauseAtNight,
                $this->timezone->for($locked->brand_id),
            ),
        ])->save();

        return [$run, $locked, $type, $messageBrandId, $payload, $inAppOnly, count($resolved->everyone())];
    }

    public static function subjectRef(Notice $notice): NoticeSubjectRef
    {
        return new NoticeSubjectRef(
            typeKey: $notice->notice_type,
            operatorId: $notice->operator_id,
            brandId: $notice->brand_id,
            subjectType: $notice->subject_type,
            subjectId: $notice->subject_id,
            payload: $notice->payload,
        );
    }

    /**
     * Audit first, in its own guard, at the outermost commit: the stage is
     * committed (or the raise's caller rolls it back, and then it never
     * happened), and a failing listener must neither cost the recipients
     * their mail nor surface as a failure of the tick.
     */
    private function announce(NoticeStageRun $run, Notice $notice): void
    {
        $event = new NoticeStageReached(
            noticeId: (string) $notice->getKey(),
            noticeType: $notice->notice_type,
            operatorId: $notice->operator_id,
            brandId: $notice->brand_id,
            subjectType: $notice->subject_type,
            subjectId: $notice->subject_id,
            stagePosition: $run->stage_position,
            notifiedUserIds: $run->notified_user_ids,
            skippedUserIds: $run->skipped_user_ids,
            onCallGap: $run->on_call_gap,
        );

        DB::afterCommit(static function () use ($event): void {
            try {
                event($event);
            } catch (Throwable $exception) {
                Log::error('The audit event of a notice stage failed after the stage was committed.', [
                    'notice_id' => $event->noticeId,
                    'stage' => $event->stagePosition,
                    'reason' => $exception->getMessage(),
                ]);
            }
        });
    }

    /**
     * After a failed stage: due again a minute from now, or when a delayed
     * stage 1 is due if that is later. Guarded like any arming — never moves
     * a clock another writer set ahead, never touches an acknowledged
     * notice — and guarded itself, so a failing arm is logged instead of
     * hiding the failure it follows (#483). When stage 1's due time cannot
     * be read either (the chain's tables are what failed), a minute from now
     * it is: the tick then re-reads it and re-arms for the real due time
     * before paging anybody (`rearmedForLaterDue()`).
     *
     * Public for `RaiseNotice`, whose stage 1 can fail before the runner is
     * reached (reading its due time); Support's `StartEscalation` armed the
     * same retry (#494).
     */
    public function armRetry(Notice $notice): void
    {
        try {
            $soonest = CarbonImmutable::now()->addMinute();
            $retryAt = $soonest;

            if ($notice->stage_reached === 0 && $notice->delivery_mode !== NoticeDelivery::InAppOnly) {
                try {
                    $due = $this->firstDueAt($notice);
                } catch (Throwable) {
                    $due = null;
                }

                $retryAt = $due !== null && $due->greaterThan($soonest) ? $due : $soonest;
            }

            Notice::query()
                ->whereKey($notice->getKey())
                ->whereNull('acknowledged_at')
                ->where('stage_reached', $notice->stage_reached)
                ->where(fn ($query) => $query->whereNull('next_stage_at')->orWhere('next_stage_at', '<=', CarbonImmutable::now()))
                ->update(['next_stage_at' => $retryAt]);
        } catch (Throwable $exception) {
            Log::error('Re-arming the clock of a failed notice stage failed too.', [
                'notice_id' => (string) $notice->getKey(),
                'reason' => $exception->getMessage(),
            ]);
        }
    }

    private function rearmedForLaterDue(Notice $notice): bool
    {
        $due = $this->firstDueAt($notice);

        if ($due === null || $due->lessThanOrEqualTo(CarbonImmutable::now())) {
            return false;
        }

        $notice->newQuery()->whereKey($notice->getKey())->update(['next_stage_at' => $due]);
        $notice->next_stage_at = $due;
        $notice->syncOriginalAttribute('next_stage_at');

        return true;
    }

    /**
     * Only the notified: a person skipped earlier for want of access may be
     * reached by a later stage once they have it.
     *
     * @return list<string>
     */
    private function notifiedEarlier(Notice $notice): array
    {
        $ids = [];

        foreach (NoticeStageRun::query()->where('notice_id', $notice->getKey())->pluck('notified_user_ids') as $list) {
            $ids = [...$ids, ...$list];
        }

        return array_values(array_unique($ids));
    }

    private function clearClock(Notice $notice): void
    {
        if ($notice->next_stage_at !== null) {
            $notice->newQuery()->whereKey($notice->getKey())->update(['next_stage_at' => null]);
            $notice->next_stage_at = null;
            $notice->syncOriginalAttribute('next_stage_at');
        }
    }
}
