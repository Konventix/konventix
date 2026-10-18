<?php

declare(strict_types=1);

namespace Konventix\Support\Actions;

use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Support\Enums\Permission;
use Konventix\Support\Escalation\EscalationClock;
use Konventix\Support\Escalation\EscalationTimezone;
use Konventix\Support\Lookups\EscalationStages;
use Konventix\Support\Models\SupportRequest;
use Konventix\Support\Models\SupportRequestEscalation;
use Throwable;

/**
 * Stage 1 of the escalation for a request that was just opened (#494) — what
 * `EscalateOnRequestOpened` did inline. It sends the stage at once when it is
 * due now, otherwise arms the clock for `support:escalate`
 * ({@see EscalateSupportRequest::opened()}).
 *
 * Nothing that goes wrong here may fail the report, so a failure is logged
 * and swallowed — after arming the clock for the later of stage 1's own due
 * time and one minute from now, which is the only way the tick can retry a
 * stage 1 that never committed. The write is guarded like the Action's own
 * arming: never overwrite a clock or a stage another writer already set.
 *
 * Dispatched by the listener as `support:escalate-on-open`; system-only.
 */
final class StartEscalation implements AuthorizesRows, AuthorizingAction
{
    public function __construct(
        private readonly EscalateSupportRequest $escalate,
        private readonly EscalationStages $stages,
        private readonly EscalationTimezone $timezone,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageEscalation;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $actor->type === ActorType::System;
    }

    public function handle(SupportRequest $request): ?SupportRequestEscalation
    {
        try {
            return $this->escalate->opened($request);
        } catch (Throwable $exception) {
            // Stage 1 rolled back, so the clock is still null and the tick
            // would never see this request. Arm it for when stage 1 is due
            // but not sooner than the next minute; `support:escalate` then
            // runs stage `escalation_stage + 1` = 1, and the unique stage row
            // stops a duplicate if the opening had in fact succeeded in the
            // meantime.
            SupportRequest::query()
                ->whereKey($request->getKey())
                ->where('escalation_stage', 0)
                ->whereNull('next_escalation_at')
                ->update(['next_escalation_at' => $this->retryAt($request)]);

            Log::error('Stage 1 of a new support request failed; the escalation tick retries it.', [
                'request_id' => (string) $request->getKey(),
                'reason' => $exception->getMessage(),
            ]);

            return null;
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
            $timing = $this->stages->timingFor($request, 1);

            if ($timing === null) {
                return $soonest;
            }

            $due = EscalationClock::dueAt(
                $request->created_at ?? CarbonImmutable::now(),
                $timing['delay'],
                $timing['pause'],
                $this->timezone->for($request->filed_on_brand_id),
            );

            return $due->greaterThan($soonest) ? $due : $soonest;
        } catch (Throwable) {
            return $soonest;
        }
    }
}
