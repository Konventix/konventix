<?php

declare(strict_types=1);

namespace Konventix\Messaging\Notices;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Konventix\Messaging\Contracts\OnCallRoster;
use Konventix\Messaging\Models\ChainStage;
use Konventix\Messaging\Models\Notice;
use Konventix\Messaging\Models\NoticeSetting;
use Konventix\Platform\Enums\Permission as PlatformPermission;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Permissions\PermissionHolders;
use Konventix\Platform\Permissions\RoleHolders;

/**
 * Which stage is "stage N" of a notice type for an operator, right now, and
 * whom it reaches (D-NTF-01/-03; Support's `EscalationStages`, generalised).
 *
 * The chain is the operator's configured stages for the type, or — while
 * there are none — the type's default chain (D-ESC-08, D-NTF-06). It is read
 * fresh at every call and never snapshotted per notice (design 2026-10-15
 * §4): fixing a chain helps notices already in flight. A position beyond the
 * current chain answers null — "nothing further is due".
 *
 * A stage limited to brands (D-NTF-03) is passed over for a notice raised
 * elsewhere: `nextApplicable()` skips it, so its delay is never waited for.
 *
 * The operator is the notice's, not the request's `OperatorContext`: the
 * tick runs in the scheduler where no operator is resolved. `Brand` is the
 * one foreign model the boundary lets a module read (ADR-0004).
 */
final class ChainStages
{
    public function __construct(
        private readonly NoticeGroups $groups,
        private readonly RoleHolders $roleHolders,
        private readonly PermissionHolders $permissionHolders,
        private readonly OnCallRoster $onCall,
    ) {}

    /**
     * The operator's configured stages for one type, as stored.
     *
     * @return list<ConfiguredChainStage>
     */
    public function configured(string $operatorId, string $typeKey): array
    {
        return $this->hydrate(ChainStage::query()
            ->where('operator_id', $operatorId)
            ->where('notice_type', $typeKey)
            ->orderBy('position')
            ->get());
    }

    /**
     * The given stage rows with the targets each names (read model of the
     * chains page, which gets the rows through `NoticeChainSettingsQuery`).
     *
     * @param  Collection<int, ChainStage>  $stages
     * @return list<ConfiguredChainStage>
     */
    public function hydrate(Collection $stages): array
    {
        if ($stages->isEmpty()) {
            return [];
        }

        $ids = $stages->modelKeys();
        $users = $this->byStage('messaging_chain_stage_members', 'user_id', $ids);
        $groups = $this->byStage('messaging_chain_stage_groups', 'group_id', $ids);
        $roles = $this->byStage('messaging_chain_stage_roles', 'role_key', $ids);

        return array_values($stages->map(fn (ChainStage $stage): ConfiguredChainStage => new ConfiguredChainStage(
            position: $stage->position,
            delayMinutes: $stage->delay_minutes,
            pauseAtNight: $stage->pause_at_night,
            targets: new ChainStageTargets(
                userIds: $users[$stage->getKey()] ?? [],
                groupIds: $groups[$stage->getKey()] ?? [],
                roleKeys: $roles[$stage->getKey()] ?? [],
                onCall: $stage->includes_on_call,
            ),
            brandIds: $stage->brand_ids,
        ))->all());
    }

    /**
     * The chain a type runs for an operator: the configured stages, or the
     * type's default chain while there are none.
     *
     * @return list<ConfiguredChainStage>
     */
    public function effective(string $operatorId, NoticeType $type): array
    {
        $configured = $this->configured($operatorId, $type->key);

        return $configured !== [] ? $configured : $this->defaults($type);
    }

    /**
     * The type's default chain in the shape of configured stages.
     *
     * @return list<ConfiguredChainStage>
     */
    public function defaults(NoticeType $type): array
    {
        $stages = [];

        foreach ($type->defaultChain as $index => $stage) {
            $stages[] = new ConfiguredChainStage(
                position: $index + 1,
                delayMinutes: $stage->delayMinutes,
                pauseAtNight: $stage->pauseAtNight,
                targets: new ChainStageTargets(
                    roleKeys: $stage->roleKeys,
                    onCall: $stage->onCall,
                    permissions: $stage->permissions,
                    operatorAdmins: $stage->operatorAdmins,
                ),
                requiresBrand: $stage->brandOnly,
                isDefault: true,
            );
        }

        return $stages;
    }

    /**
     * The first stage after `$after` that applies to a notice on this brand.
     *
     * @param  list<ConfiguredChainStage>  $chain
     */
    public function nextApplicable(array $chain, ?string $brandId, int $after): ?ConfiguredChainStage
    {
        foreach ($chain as $stage) {
            if ($stage->position > $after && $stage->appliesTo($brandId)) {
                return $stage;
            }
        }

        return null;
    }

    /**
     * The people a stage means for a notice on this brand, right now: named
     * people, group members, role holders on the brand (every operator brand
     * for a notice without one), capability holders on the brand, the
     * operator's admins, and whoever is on call at `$at`. Read at stage time,
     * so a role change or a group edit applies without touching the stages.
     */
    public function resolve(ConfiguredChainStage $stage, string $operatorId, ?string $brandId, CarbonImmutable $at): ResolvedChainStage
    {
        $targets = $stage->targets;
        $ids = [...$targets->userIds, ...$this->groups->memberIdsOf($targets->groupIds)];

        if ($targets->roleKeys !== []) {
            $brandIds = $brandId !== null ? [$brandId] : $this->brandIdsOf($operatorId);

            foreach ($this->roleHolders->userIdsWithRoleKeys($brandIds, $targets->roleKeys) as $holders) {
                $ids = [...$ids, ...$holders];
            }
        }

        if ($brandId !== null) {
            foreach ($targets->permissions as $permission) {
                $ids = [...$ids, ...$this->permissionHolders->userIdsWithPermission($brandId, $permission)];
            }
        }

        if ($targets->operatorAdmins) {
            $ids = [...$ids, ...$this->operatorAdminsOf($operatorId)];
        }

        return new ResolvedChainStage(
            position: $stage->position,
            delayMinutes: $stage->delayMinutes,
            pauseAtNight: $stage->pauseAtNight,
            userIds: array_values(array_unique($ids)),
            includesOnCall: $targets->onCall,
            onCallUserIds: $targets->onCall ? array_values(array_unique($this->onCall->usersOnCall($operatorId, $at))) : [],
        );
    }

    /**
     * The operator's delivery mode for a type (D-NTF-05): its setting, or the
     * type's declared default.
     */
    public function deliveryFor(string $operatorId, NoticeType $type): NoticeDelivery
    {
        $setting = NoticeSetting::query()
            ->where('operator_id', $operatorId)
            ->where('notice_type', $type->key)
            ->first();

        return $setting === null ? $type->defaultDelivery : $setting->delivery_mode;
    }

    /**
     * Holders of `platform.access-admin` on the operator's team — the console
     * itself (D-ESC-08 stage 1, D-NTF-06 stage 1).
     *
     * @return list<string>
     */
    public function operatorAdminsOf(string $operatorId): array
    {
        return $this->permissionHolders->userIdsWithPermission($operatorId, PlatformPermission::AccessAdmin->value);
    }

    /**
     * @return list<string>
     */
    public function brandIdsOf(string $operatorId): array
    {
        return array_values(Brand::query()
            ->where('operator_id', $operatorId)
            ->orderBy('created_at')
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all());
    }

    /**
     * The operator's brands by id, the same set `brandIdsOf()` names: the
     * chains page labels brand filters and warnings with it.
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
     * The operator a notice belongs to: the brand's; for a subject without a
     * brand the one the caller names, else the one the request resolved, else
     * the instance's operator behind its oldest brand (ADR-0001). The notice
     * row stores the answer, so the tick never guesses again (#483).
     */
    public function operatorIdFor(?string $brandId, ?string $operatorId = null): ?string
    {
        if ($brandId !== null) {
            $owner = Brand::query()->whereKey($brandId)->value('operator_id');

            return is_string($owner) ? $owner : null;
        }

        if ($operatorId !== null) {
            return $operatorId;
        }

        $fromRequest = app(OperatorContext::class)->id();

        if ($fromRequest !== null) {
            return $fromRequest;
        }

        $owner = Brand::query()->oldest('created_at')->value('operator_id');

        return is_string($owner) ? $owner : null;
    }

    /**
     * The brand a notice's messages are booked on: Messaging is brand-scoped
     * down to its delivery log, so a notice without a brand is sent on the
     * operator's oldest brand while the notice itself stays brandless (the
     * same rule as Support's `ResolvesConsoleFallbacks`). Null when the
     * operator has no brand at all.
     */
    public function messagingBrandId(Notice $notice): ?string
    {
        if ($notice->brand_id !== null) {
            return $notice->brand_id;
        }

        $brandId = Brand::query()
            ->where('operator_id', $notice->operator_id)
            ->oldest('created_at')
            ->value('id');

        return is_string($brandId) ? $brandId : null;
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
