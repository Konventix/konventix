<?php

declare(strict_types=1);

namespace Konventix\Support\Lookups;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Permissions\RoleHolders;
use Konventix\Support\Escalation\ConfiguredEscalationStage;
use Konventix\Support\Escalation\EscalationStage;
use Konventix\Support\Escalation\EscalationTargets;
use Konventix\Support\Listeners\Concerns\ResolvesConsoleFallbacks;
use Konventix\Support\Models\SupportEscalationStage;
use Konventix\Support\Models\SupportRequest;

/**
 * Which stage is "stage N" for a request, right now (D-ESC-01, D-ESC-08).
 *
 * A stage names three kinds of target: accounts, escalation groups and
 * roles. `configured()` returns them as stored; `stageFor()` resolves them
 * into the people for one request (#495).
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

    public function __construct(
        private readonly TriageHolders $triageHolders,
        private readonly EscalationGroups $groups,
        private readonly RoleHolders $roleHolders,
    ) {}

    /**
     * @return list<ConfiguredEscalationStage>
     */
    public function configured(string $operatorId): array
    {
        return $this->hydrate(SupportEscalationStage::query()->where('operator_id', $operatorId)->orderBy('position')->get());
    }

    /**
     * The given stage rows with the targets each names (read model of the
     * settings page, which gets the rows through `EscalationSettingsQuery`).
     *
     * @param  Collection<int, SupportEscalationStage>  $stages
     * @return list<ConfiguredEscalationStage>
     */
    public function hydrate(Collection $stages): array
    {
        if ($stages->isEmpty()) {
            return [];
        }

        $ids = $stages->modelKeys();
        $users = $this->byStage('support_escalation_stage_members', 'user_id', $ids);
        $groups = $this->byStage('support_escalation_stage_groups', 'group_id', $ids);
        $roles = $this->byStage('support_escalation_stage_roles', 'role_key', $ids);

        return array_values($stages->map(fn (SupportEscalationStage $stage): ConfiguredEscalationStage => new ConfiguredEscalationStage(
            position: $stage->position,
            delayMinutes: $stage->delay_minutes,
            pauseAtNight: $stage->pause_at_night,
            targets: new EscalationTargets(
                userIds: $users[$stage->getKey()] ?? [],
                groupIds: $groups[$stage->getKey()] ?? [],
                roleKeys: $roles[$stage->getKey()] ?? [],
            ),
        ))->all());
    }

    /**
     * The people a stage means for this request, right now: the named people,
     * the members of its groups, and the holders of its roles on the filing
     * brand (every operator brand for a console filing). Read at stage time, so
     * a role change or a group edit applies without touching the stages.
     */
    public function resolve(ConfiguredEscalationStage $stage, SupportRequest $request, string $operatorId): EscalationStage
    {
        $brandIds = $request->filed_on_brand_id !== null ? [$request->filed_on_brand_id] : $this->brandIdsOf($operatorId);
        $ids = [...$stage->targets->userIds, ...$this->groups->memberIdsOf($stage->targets->groupIds)];

        foreach ($this->roleHolders->userIdsWithRoleKeys($brandIds, $stage->targets->roleKeys) as $holders) {
            $ids = [...$ids, ...$holders];
        }

        return new EscalationStage($stage->position, $stage->delayMinutes, $stage->pauseAtNight, array_values(array_unique($ids)));
    }

    /**
     * The operator's brands by id, the same set `brandIdsOf()` names: the
     * settings page labels role warnings with it, so the page offers exactly
     * the roles the save accepts.
     *
     * @return array<string, string>
     */
    public function brandNamesOf(string $operatorId): array
    {
        return Brand::query()
            ->whereIn('id', $this->brandIdsOf($operatorId))
            ->pluck('name', 'id')
            ->mapWithKeys(fn (mixed $name, mixed $id): array => [(string) $id => (string) $name])
            ->all();
    }

    /**
     * @return list<string>
     */
    public function brandIdsOf(string $operatorId): array
    {
        return array_values(Brand::query()->where('operator_id', $operatorId)->orderBy('created_at')->orderBy('id')->pluck('id')->map(fn (mixed $id): string => (string) $id)->all());
    }

    public function operatorIdFor(SupportRequest $request): ?string
    {
        if ($request->filed_on_brand_id !== null) {
            $operatorId = Brand::query()->whereKey($request->filed_on_brand_id)->value('operator_id');

            return is_string($operatorId) ? $operatorId : null;
        }

        return $this->consoleOperatorId();
    }

    /**
     * When a stage is due, without resolving who it reaches: the delay and the
     * night pause of "stage N" as `stageFor()` would answer them, or null when
     * there is no such stage. Reading the timing costs no recipient queries.
     *
     * @return array{delay: int, pause: bool}|null
     */
    public function timingFor(SupportRequest $request, int $position): ?array
    {
        $operatorId = $this->operatorIdFor($request);

        if ($operatorId === null || $position < 1) {
            return null;
        }

        $configured = $this->configured($operatorId);

        if ($configured !== []) {
            foreach ($configured as $stage) {
                if ($stage->position === $position) {
                    return ['delay' => $stage->delayMinutes, 'pause' => $stage->pauseAtNight];
                }
            }

            return null;
        }

        return match (true) {
            $position === 1 => ['delay' => 0, 'pause' => false],
            $position === 2 && $request->filed_on_brand_id !== null => ['delay' => EscalationStage::FALLBACK_DELAY_MINUTES, 'pause' => true],
            default => null,
        };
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
                    return $this->resolve($stage, $request, $operatorId);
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

    /**
     * @param  array<int, int|string>  $stageIds
     * @return array<string, list<string>>
     */
    private function byStage(string $table, string $column, array $stageIds): array
    {
        $byStage = [];

        foreach (DB::table($table)->whereIn('stage_id', $stageIds)->orderBy($column)->get(['stage_id', $column]) as $row) {
            $byStage[(string) $row->stage_id][] = (string) $row->{$column};
        }

        return $byStage;
    }
}
