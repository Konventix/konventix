<?php

declare(strict_types=1);

namespace Konventix\Support\Lookups;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Konventix\Support\Models\SupportEscalationGroup;

/**
 * An operator's escalation groups and who is in them (#495). Read fresh at
 * every call, like the stage list.
 */
final class EscalationGroups
{
    /**
     * By name, case-insensitive.
     *
     * @return list<array{id: string, name: string, userIds: list<string>}>
     */
    public function forOperator(string $operatorId): array
    {
        return $this->describe(SupportEscalationGroup::query()
            ->where('operator_id', $operatorId)
            ->orderByRaw('lower(name)')
            ->orderBy('name')
            ->get());
    }

    /**
     * The given groups with their members (read model of the settings page,
     * which gets the rows through `EscalationGroupsQuery`).
     *
     * @param  Collection<int, SupportEscalationGroup>  $groups
     * @return list<array{id: string, name: string, userIds: list<string>}>
     */
    public function describe(Collection $groups): array
    {
        if ($groups->isEmpty()) {
            return [];
        }

        $members = DB::table('support_escalation_group_members')
            ->whereIn('group_id', $groups->modelKeys())
            ->orderBy('user_id')
            ->get()
            ->groupBy('group_id');

        return array_values($groups
            ->map(fn (SupportEscalationGroup $group): array => [
                'id' => (string) $group->getKey(),
                'name' => $group->name,
                'userIds' => array_values(($members->get($group->getKey()) ?? collect())
                    ->pluck('user_id')
                    ->map(fn (mixed $id): string => (string) $id)
                    ->all()),
            ])
            ->all());
    }

    /**
     * Filters on the group ids alone: stages only ever link the operator's
     * own groups (validated on save), so an id is never re-checked against
     * an operator here.
     *
     * @param  list<string>  $groupIds
     * @return list<string>
     */
    public function memberIdsOf(array $groupIds): array
    {
        if ($groupIds === []) {
            return [];
        }

        return array_values(DB::table('support_escalation_group_members')
            ->whereIn('group_id', $groupIds)
            ->distinct()
            ->orderBy('user_id')
            ->pluck('user_id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all());
    }
}
