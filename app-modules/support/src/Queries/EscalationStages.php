<?php

declare(strict_types=1);

namespace Konventix\Support\Queries;

use Illuminate\Support\Facades\DB;
use Konventix\Platform\Models\Brand;
use Konventix\Support\Escalation\EscalationStage;
use Konventix\Support\Listeners\Concerns\ResolvesConsoleFallbacks;
use Konventix\Support\Models\SupportEscalationStage;
use Konventix\Support\Models\SupportRequest;

/**
 * Which stage is "stage N" for a request, right now (D-ESC-01, D-ESC-08).
 *
 * Read fresh at every call and never snapshotted per request (design §4):
 * fixing a stage list helps requests already in flight. A position beyond
 * the current list answers null - "nothing further is due".
 *
 * The operator is the filing brand's, not the request's `OperatorContext`:
 * the tick runs in the scheduler where no operator is resolved.
 */
final class EscalationStages
{
    use ResolvesConsoleFallbacks;

    public function __construct(private readonly TriageHolders $triageHolders) {}

    /**
     * @return list<EscalationStage>
     */
    public function configured(string $operatorId): array
    {
        $stages = SupportEscalationStage::query()
            ->where('operator_id', $operatorId)
            ->orderBy('position')
            ->get();

        if ($stages->isEmpty()) {
            return [];
        }

        $members = DB::table('support_escalation_stage_members')
            ->whereIn('stage_id', $stages->modelKeys())
            ->orderBy('user_id')
            ->get()
            ->groupBy('stage_id');

        return array_values($stages
            ->map(fn (SupportEscalationStage $stage): EscalationStage => new EscalationStage(
                position: $stage->position,
                delayMinutes: $stage->delay_minutes,
                pauseAtNight: $stage->pause_at_night,
                userIds: array_values(($members->get($stage->getKey()) ?? collect())
                    ->pluck('user_id')
                    ->map(fn (mixed $id): string => (string) $id)
                    ->all()),
            ))
            ->all());
    }

    public function operatorIdFor(SupportRequest $request): ?string
    {
        if ($request->filed_on_brand_id !== null) {
            $operatorId = Brand::query()->whereKey($request->filed_on_brand_id)->value('operator_id');

            return is_string($operatorId) ? $operatorId : null;
        }

        return $this->consoleOperatorId();
    }

    public function stageFor(SupportRequest $request, int $position): ?EscalationStage
    {
        $operatorId = $this->operatorIdFor($request);

        if ($operatorId === null || $position < 1) {
            return null;
        }

        $configured = $this->configured($operatorId);

        if ($configured !== []) {
            foreach ($configured as $stage) {
                if ($stage->position === $position) {
                    return $stage;
                }
            }

            return null;
        }

        return match (true) {
            $position === 1 => new EscalationStage(1, 0, false, $this->triageHolders->forOperator($operatorId), true),
            $position === 2 && $request->filed_on_brand_id !== null => new EscalationStage(
                2,
                EscalationStage::FALLBACK_DELAY_MINUTES,
                true,
                $this->triageHolders->forBrand($request->filed_on_brand_id),
                true,
            ),
            default => null,
        };
    }
}
