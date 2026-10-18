<?php

declare(strict_types=1);

namespace Konventix\Support\Actions;

use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Konventix\Messaging\Data\SendMessageRequest;
use Konventix\Messaging\Sending\SendMessage;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Support\Data\SupportNoticeData;
use Konventix\Support\Enums\Permission;
use Konventix\Support\Escalation\EscalationClock;
use Konventix\Support\Escalation\EscalationTimezone;
use Konventix\Support\Events\SupportRequestEscalated;
use Konventix\Support\Listeners\Concerns\ResolvesConsoleFallbacks;
use Konventix\Support\Lookups\EscalationStages;
use Konventix\Support\Lookups\RequestViewers;
use Konventix\Support\Models\SupportRequest;
use Konventix\Support\Models\SupportRequestEscalation;
use Konventix\Support\Notices\RequestNotices;
use Throwable;

/**
 * Notifies one stage of one request (design 2026-10-15 §5), idempotently.
 *
 * Everything that decides happens in one transaction with the request row
 * locked and **re-read under the lock**: a tick that loaded the request at
 * 09:58 and runs at 10:00 sees the `seen_at` somebody stamped at 09:59, and
 * two ticks for the same stage take turns instead of both sending. The
 * unique `(request, stage_position)` row is the idempotency key (D-ESC-10);
 * a unique violation that still slips through means the other writer won.
 *
 * **In addition to the alert, never instead of it** (D-SUP-10): a "purchase
 * affected" report also raises `KonventixSupportPurchaseAffected`. This is
 * the in-application process, on Support's own topic (D-SUP-06).
 *
 * Every stage, stage 1 included, stops at a reaction (D-ESC-05): a delayed
 * stage 1 that somebody beat to the request is not sent. A fresh request has
 * no reaction (no seen, no assignee, state received, no staff message), so an
 * immediate stage 1 is unaffected. `OpenSupportRequest` writes the message
 * into the request row and creates no message row, which is why. A stage
 * with no recipient left is recorded, warned about and still counts: the
 * chain goes on, because a stale member must not silence it.
 *
 * The stage's people are resolved at stage time (`EscalationStages::stageFor`):
 * named accounts, group members and role holders on the filing brand, so the
 * dedupe against earlier stages and the viewer guard below work on the same
 * list whatever kind of target reached a person.
 *
 * The notice payload is built inside the transaction, so a failure before
 * the commit rolls the stage back; the tick retries a stage 2+ by itself,
 * and a stage 1 is retried because `EscalateOnRequestOpened` arms the clock
 * when it fails. After the commit the audit event goes first, then the sends; each is guarded on its
 * own and a failure is logged and not retried - one hard-bounced address
 * costs nobody else their notice, and no failure here ever fails the report
 * that caused it. Scoped bindings are resolved at call time
 * (`.ai/rules/listeners.md`), not in the constructor.
 *
 * The dispatcher entry is `handle()`; `opened()` stays public for
 * `StartEscalation` and the tests.
 */
final class EscalateSupportRequest implements AuthorizesRows, AuthorizingAction
{
    use ResolvesConsoleFallbacks;

    public static function capability(): BackedEnum
    {
        return Permission::ManageEscalation;
    }

    /**
     * A tick over due requests: nobody asks for it by hand, the scheduler
     * does, as `support:escalate`. (`opened()` is reached through
     * `StartEscalation`, `support:escalate-on-open`.)
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $actor->type === ActorType::System;
    }

    public function __construct(
        private readonly EscalationStages $stages,
        private readonly RequestViewers $viewers,
        private readonly SendMessage $sendMessage,
        private readonly RequestNotices $notices,
        private readonly EscalationTimezone $timezone,
    ) {}

    /**
     * Stage 1 at the opening (#494): sent at once when it is due now, otherwise
     * the clock is armed and `support:escalate` runs it as `escalation_stage + 1`.
     * The delay counts from the request's creation ("ab Eingang"), in the filing
     * brand's zone; delay 0 with a night pause is immediate by day and 08:00 at
     * night. Without a resolvable stage `handle()` keeps its warning path.
     */
    public function opened(SupportRequest $request): ?SupportRequestEscalation
    {
        $timing = $this->stages->timingFor($request, 1);

        if ($timing === null) {
            return $this->handle($request, 1);
        }

        $now = CarbonImmutable::now();
        $due = EscalationClock::dueAt(
            $request->created_at ?? $now,
            $timing['delay'],
            $timing['pause'],
            $this->timezone->for($request->filed_on_brand_id),
        );

        if ($due->lessThanOrEqualTo($now)) {
            return $this->handle($request, 1);
        }

        // Guarded like the listener's retry arm: never overwrite a clock or a
        // stage another writer already set.
        SupportRequest::query()
            ->whereKey($request->getKey())
            ->where('escalation_stage', 0)
            ->whereNull('next_escalation_at')
            ->update(['next_escalation_at' => $due]);

        return null;
    }

    public function handle(SupportRequest $request, int $position): ?SupportRequestEscalation
    {
        try {
            $outcome = DB::transaction(fn (): ?array => $this->reach($request, $position));
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        if ($outcome === null) {
            return null;
        }

        [$escalation, $locked, $messageBrandId, $holders, $payload] = $outcome;

        if ($escalation->notified_user_ids === []) {
            Log::warning('A support request reached nobody: no holder or no brand to send on.', [
                'request_id' => $locked->getKey(),
                'brand_id' => $locked->filed_on_brand_id,
                'stage' => $position,
                'holders' => $holders,
            ]);
        }

        // Audit first, in its own guard: the stage is committed, so a
        // failing listener must neither cost the recipients their mail nor
        // surface as a failure of the tick.
        try {
            event(new SupportRequestEscalated(
                requestId: (string) $locked->getKey(),
                brandId: $locked->filed_on_brand_id,
                stagePosition: $position,
                notifiedUserIds: $escalation->notified_user_ids,
                skippedUserIds: $escalation->skipped_user_ids,
            ));
        } catch (Throwable $exception) {
            Log::error('The audit event of a support escalation failed after the stage was committed.', [
                'request_id' => (string) $locked->getKey(),
                'stage' => $position,
                'reason' => $exception->getMessage(),
            ]);
        }

        foreach ($escalation->notified_user_ids as $userId) {
            try {
                $this->sendMessage->handle(new SendMessageRequest(
                    recipientId: $userId,
                    templateKey: 'support.request-notice',
                    payload: $payload,
                    brandId: $messageBrandId,
                    topicKey: 'support.requests',
                    // The topic is digestable for calmer sends; a stage
                    // notice is not one of them (D-ESC-07). The night pause
                    // already decided *when* the stage fires.
                    urgent: true,
                ));
            } catch (Throwable $exception) {
                Log::warning('A support request notice could not be sent.', [
                    'request_id' => $locked->getKey(),
                    'user_id' => $userId,
                    'reason' => $exception->getMessage(),
                ]);
            }
        }

        return $escalation;
    }

    /**
     * @return array{0: SupportRequestEscalation, 1: SupportRequest, 2: string, 3: int, 4: SupportNoticeData}|null
     */
    private function reach(SupportRequest $request, int $position): ?array
    {
        /** @var SupportRequest|null $locked */
        $locked = SupportRequest::query()->whereKey($request->getKey())->lockForUpdate()->first();

        if ($locked === null) {
            return null;
        }

        $alreadyReached = SupportRequestEscalation::query()
            ->where('support_request_id', $locked->getKey())
            ->where('stage_position', $position)
            ->exists();

        if ($alreadyReached) {
            return null;
        }

        if ($locked->hasReaction()) {
            $this->clearClock($locked);

            return null;
        }

        // A clock armed too early (a failed opening falls back to now + 1 minute)
        // must not page people before a delayed stage 1 is due: re-arm it.
        if ($position === 1 && $locked->escalation_stage === 0 && $this->rearmedForLaterDue($locked)) {
            return null;
        }

        $stage = $this->stages->stageFor($locked, $position);
        $operatorId = $this->stages->operatorIdFor($locked);
        $messageBrandId = $this->messagingBrandId($locked->filed_on_brand_id, $operatorId);

        if ($stage === null || $messageBrandId === null) {
            $this->clearClock($locked);

            if ($position === 1) {
                Log::warning('A support request reached nobody: no holder or no brand to send on.', [
                    'request_id' => $locked->getKey(),
                    'brand_id' => $locked->filed_on_brand_id,
                    'holders' => 0,
                ]);
            }

            return null;
        }

        $candidates = array_values(array_diff(array_unique($stage->userIds), $this->notifiedEarlier($locked)));
        $viewers = $this->viewers->forBrand($locked->filed_on_brand_id);
        $notified = array_values(array_intersect($candidates, $viewers));
        $skipped = array_values(array_diff($candidates, $viewers));

        // Built before anything is written: a payload that cannot be built
        // rolls the whole stage back, so a later tick can retry it.
        $payload = $this->notices->opened($locked);

        $escalation = SupportRequestEscalation::query()->create([
            'support_request_id' => $locked->getKey(),
            'stage_position' => $position,
            'notified_user_ids' => $notified,
            'skipped_user_ids' => $skipped,
            'escalated_at' => now(),
        ]);

        $next = $this->stages->timingFor($locked, $position + 1);

        $locked->forceFill([
            'escalation_stage' => max($locked->escalation_stage, $position),
            'next_escalation_at' => $next === null ? null : EscalationClock::dueAt(
                CarbonImmutable::now(),
                $next['delay'],
                $next['pause'],
                $this->timezone->for($locked->filed_on_brand_id),
            ),
        ])->save();

        return [$escalation, $locked, $messageBrandId, count($stage->userIds), $payload];
    }

    private function rearmedForLaterDue(SupportRequest $request): bool
    {
        $timing = $this->stages->timingFor($request, 1);

        if ($timing === null) {
            return false;
        }

        $due = EscalationClock::dueAt(
            $request->created_at ?? CarbonImmutable::now(),
            $timing['delay'],
            $timing['pause'],
            $this->timezone->for($request->filed_on_brand_id),
        );

        if ($due->lessThanOrEqualTo(CarbonImmutable::now())) {
            return false;
        }

        $request->newQuery()->whereKey($request->getKey())->update(['next_escalation_at' => $due]);
        $request->next_escalation_at = $due;
        $request->syncOriginalAttribute('next_escalation_at');

        return true;
    }

    /**
     * Only the notified: a person skipped earlier for want of access is
     * allowed to be reached by a later stage once they have it.
     *
     * @return list<string>
     */
    private function notifiedEarlier(SupportRequest $request): array
    {
        $ids = [];

        foreach (SupportRequestEscalation::query()->where('support_request_id', $request->getKey())->pluck('notified_user_ids') as $list) {
            $ids = [...$ids, ...$list];
        }

        return array_values(array_unique($ids));
    }

    private function clearClock(SupportRequest $request): void
    {
        if ($request->next_escalation_at !== null) {
            $request->newQuery()->whereKey($request->getKey())->update(['next_escalation_at' => null]);
            $request->next_escalation_at = null;
            $request->syncOriginalAttribute('next_escalation_at');
        }
    }
}
