<?php

declare(strict_types=1);

namespace Konventix\Support\Listeners;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Konventix\Support\Actions\EscalateSupportRequest;
use Konventix\Support\Escalation\EscalationClock;
use Konventix\Support\Escalation\EscalationTimezone;
use Konventix\Support\Events\SupportRequestOpened;
use Konventix\Support\Models\SupportRequest;
use Konventix\Support\Queries\EscalationStages;
use Throwable;

/**
 * The operators' half of `SupportRequestOpened` (design §7): stage 1 of the
 * escalation: at once, or armed for the tick when it has a delay or is inside
 * its night pause. Who stage 1 is - configured people or the
 * fallback - is the Action's business (D-ESC-08); this listener replaced
 * `NotifyOperatorsOnRequestOpened` and its inline copy of the recipient rule.
 *
 * Nothing that goes wrong here may fail the report, so a failure is logged
 * and swallowed - after arming the clock one minute ahead, which is the only
 * way the tick can retry a stage 1 that never committed. The Action is resolved in `handle()` (`.ai/rules/listeners.md`).
 */
final class EscalateOnRequestOpened
{
    public function handle(SupportRequestOpened $event): void
    {
        $request = SupportRequest::query()->whereKey($event->requestId)->first();

        if ($request === null) {
            return;
        }

        try {
            app(EscalateSupportRequest::class)->opened($request);
        } catch (Throwable $exception) {
            // Stage 1 rolled back, so the clock is still null and the tick
            // would never see this request. Arm it for when stage 1 is due
            // but not sooner than the next minute; `support:escalate` then
            // runs stage `escalation_stage + 1` = 1, and the unique stage row
            // stops a duplicate if this listener had in fact succeeded in
            // the meantime.
            SupportRequest::query()
                ->whereKey($event->requestId)
                ->where('escalation_stage', 0)
                ->whereNull('next_escalation_at')
                ->update(['next_escalation_at' => $this->retryAt($request)]);

            Log::error('Stage 1 of a new support request failed; the escalation tick retries it.', [
                'request_id' => $event->requestId,
                'reason' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * The later of stage 1's own due time and one minute from now; one minute
     * from now when the due time cannot be computed either.
     */
    private function retryAt(SupportRequest $request): CarbonImmutable
    {
        $soonest = CarbonImmutable::now()->addMinute();

        try {
            $stage = app(EscalationStages::class)->stageFor($request, 1);

            if ($stage === null) {
                return $soonest;
            }

            $due = EscalationClock::dueAt(
                $request->created_at ?? CarbonImmutable::now(),
                $stage->delayMinutes,
                $stage->pauseAtNight,
                app(EscalationTimezone::class)->for($request->filed_on_brand_id),
            );

            return $due->greaterThan($soonest) ? $due : $soonest;
        } catch (Throwable) {
            return $soonest;
        }
    }
}
