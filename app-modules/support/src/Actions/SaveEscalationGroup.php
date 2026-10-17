<?php

declare(strict_types=1);

namespace Konventix\Support\Actions;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Platform\Users\UserDirectory;
use Konventix\Support\Actions\Concerns\SerialisesEscalationEdits;
use Konventix\Support\Models\SupportEscalationGroup;

/**
 * Creates or saves an escalation group (#495): the name and the member list
 * are one save. Names are trimmed and unique per operator whatever the case;
 * every member must be an account the directory knows - the id arrives from
 * a browser. An empty group is allowed. The audit entry carries counts, not
 * member ids.
 */
final class SaveEscalationGroup
{
    use SerialisesEscalationEdits;

    public const int MAX_MEMBERS = 200;

    public function __construct(
        private readonly UserDirectory $directory,
        private readonly AuditRecorder $audit,
    ) {}

    /**
     * @param  list<string>  $userIds
     */
    public function create(string $operatorId, string $name, array $userIds): SupportEscalationGroup
    {
        $name = $this->validate($operatorId, $name, $userIds, null);

        return $this->persist($operatorId, $userIds, 'support.escalation-group.created', function () use ($operatorId, $name): SupportEscalationGroup {
            return SupportEscalationGroup::query()->create(['operator_id' => $operatorId, 'name' => $name]);
        });
    }

    /**
     * @param  list<string>  $userIds
     */
    public function update(SupportEscalationGroup $group, string $name, array $userIds): SupportEscalationGroup
    {
        $name = $this->validate($group->operator_id, $name, $userIds, $group->getKey());

        return $this->persist($group->operator_id, $userIds, 'support.escalation-group.updated', function () use ($group, $name): SupportEscalationGroup {
            $group->update(['name' => $name]);

            return $group;
        });
    }

    /**
     * @param  list<string>  $userIds
     * @param  callable(): SupportEscalationGroup  $write
     */
    private function persist(string $operatorId, array $userIds, string $action, callable $write): SupportEscalationGroup
    {
        $userIds = array_values(array_unique($userIds));

        try {
            return DB::transaction(function () use ($operatorId, $userIds, $action, $write): SupportEscalationGroup {
                $this->serialiseEscalation($operatorId);

                $group = $write();

                DB::table('support_escalation_group_members')->where('group_id', $group->getKey())->delete();
                DB::table('support_escalation_group_members')->insert(array_map(
                    fn (string $userId): array => ['group_id' => $group->getKey(), 'user_id' => $userId],
                    $userIds,
                ));

                $this->audit->record(
                    action: $action,
                    subjectId: $group->getKey(),
                    context: ['operator_id' => $operatorId, 'members' => count($userIds)],
                );

                return $group;
            });
        } catch (UniqueConstraintViolationException) {
            // A concurrent save took the name between the check and the write.
            throw ValidationException::withMessages(['name' => __('A group with this name exists already.')]);
        }
    }

    /**
     * @param  list<string>  $userIds
     */
    private function validate(string $operatorId, string $name, array $userIds, ?string $ignoreId): string
    {
        $name = trim($name);

        if ($name === '') {
            throw ValidationException::withMessages(['name' => __('Name the group.')]);
        }

        $taken = SupportEscalationGroup::query()
            ->where('operator_id', $operatorId)
            ->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->when($ignoreId, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages(['name' => __('A group with this name exists already.')]);
        }

        $ids = array_values(array_unique($userIds));

        if (count($ids) > self::MAX_MEMBERS) {
            throw ValidationException::withMessages(['userIds' => __('At most :max people.', ['max' => self::MAX_MEMBERS])]);
        }

        if (array_diff($ids, array_keys($this->directory->namesFor($ids))) !== []) {
            throw ValidationException::withMessages(['userIds' => __('Pick existing accounts.')]);
        }

        return $name;
    }
}
