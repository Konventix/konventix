<?php

declare(strict_types=1);

namespace Konventix\Support\Escalation;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Platform\Users\UserDirectory;
use Konventix\Support\Actions\Concerns\SerialisesEscalationEdits;
use Konventix\Support\Actions\CreateEscalationGroup;
use Konventix\Support\Actions\UpdateEscalationGroup;
use Konventix\Support\Models\SupportEscalationGroup;

/**
 * Creates or saves an escalation group (#495) for {@see CreateEscalationGroup} and {@see UpdateEscalationGroup} — not an Action itself (the dispatcher entry is theirs): the name and the member list
 * are one save. Names are trimmed and unique per operator whatever the case;
 * every member must be an account the directory knows - the id arrives from
 * a browser. An empty group is allowed. The audit entry carries counts, not
 * member ids.
 */
final class EscalationGroupWriter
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
        return $this->persist($operatorId, $name, $userIds, null, 'support.escalation-group.created', function (string $name) use ($operatorId): SupportEscalationGroup {
            return SupportEscalationGroup::query()->create(['operator_id' => $operatorId, 'name' => $name]);
        });
    }

    /**
     * @param  list<string>  $userIds
     */
    public function update(SupportEscalationGroup $group, string $name, array $userIds): SupportEscalationGroup
    {
        return $this->persist($group->operator_id, $name, $userIds, $group->getKey(), 'support.escalation-group.updated', function (string $name) use ($group): SupportEscalationGroup {
            // Gone while this save waited for the lock: a 404, not a foreign-key 500.
            if (! SupportEscalationGroup::query()->whereKey($group->getKey())->exists()) {
                throw (new ModelNotFoundException)->setModel(SupportEscalationGroup::class, [$group->getKey()]);
            }

            $group->update(['name' => $name]);

            return $group;
        });
    }

    /**
     * @param  list<string>  $userIds
     * @param  callable(string): SupportEscalationGroup  $write
     */
    private function persist(string $operatorId, string $name, array $userIds, ?string $ignoreId, string $action, callable $write): SupportEscalationGroup
    {
        $userIds = array_values(array_unique($userIds));

        try {
            return DB::transaction(function () use ($operatorId, $name, $userIds, $ignoreId, $action, $write): SupportEscalationGroup {
                // Validation runs under the lock: two saves of "Technik" and
                // "technik" cannot both pass the name check.
                $this->serialiseEscalation($operatorId);

                $group = $write($this->validate($operatorId, $name, $userIds, $ignoreId));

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
            ->whereRaw('lower(name) = lower(?)', [$name])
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
