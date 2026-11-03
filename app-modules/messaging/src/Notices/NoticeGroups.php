<?php

declare(strict_types=1);

namespace Konventix\Messaging\Notices;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Konventix\Messaging\Models\NoticeGroup;

/**
 * An operator's notice groups and who is in them (#649 AP3; Support's
 * `EscalationGroups`, #495). Read fresh at every call, like the stages: a
 * group edit applies to notices already in flight.
 */
final class NoticeGroups
{
    /**
     * By name, case-insensitive.
     *
     * @return list<array{id: string, name: string, userIds: list<string>}>
     */
    public function forOperator(string $operatorId): array
    {
        return $this->describe(NoticeGroup::query()
            ->where('operator_id', $operatorId)
            ->orderByRaw('lower(name)')
            ->orderBy('name')
            ->get());
    }

    /**
     * The given groups with their members (read model of the chains page,
     * which gets the rows through `NoticeGroupsQuery`).
     *
     * @param  Collection<int, NoticeGroup>  $groups
     * @return list<array{id: string, name: string, userIds: list<string>}>
     */
    public function describe(Collection $groups): array
    {
        if ($groups->isEmpty()) {
            return [];
        }

        $members = DB::table('messaging_notice_group_members')
            ->whereIn('group_id', $groups->modelKeys())
            ->orderBy('user_id')
            ->get()
            ->groupBy('group_id');

        return array_values($groups
            ->map(fn (NoticeGroup $group): array => [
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

        return array_values(DB::table('messaging_notice_group_members')
            ->whereIn('group_id', $groupIds)
            ->distinct()
            ->orderBy('user_id')
            ->pluck('user_id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all());
    }
}
