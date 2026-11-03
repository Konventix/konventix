<?php

declare(strict_types=1);

namespace Konventix\Messaging\Notices;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Messaging\Actions\Concerns\SerialisesNoticeChainEdits;
use Konventix\Messaging\Actions\CreateNoticeGroup;
use Konventix\Messaging\Actions\UpdateNoticeGroup;
use Konventix\Messaging\Models\NoticeGroup;
use Konventix\Platform\Users\UserDirectory;

/**
 * Creates or saves a notice group for {@see CreateNoticeGroup} and
 * {@see UpdateNoticeGroup} — not an Action itself (the dispatcher entries are
 * theirs). Support's `EscalationGroupWriter`, generalised: the name and the
 * member list are one save; names are trimmed and unique per operator
 * whatever the case; every member must be an account the directory knows —
 * the id arrives from a browser. An empty group is allowed. The audit entry
 * carries counts, not member ids, and is written inside the transaction, so a
 * save that cannot be audited is rolled back.
 */
final class NoticeGroupWriter
{
    use SerialisesNoticeChainEdits;

    public const int MAX_MEMBERS = 200;

    public function __construct(
        private readonly UserDirectory $directory,
        private readonly AuditRecorder $audit,
    ) {}

    /**
     * @param  list<string>  $userIds
     */
    public function create(string $operatorId, string $name, array $userIds): NoticeGroup
    {
        return $this->persist($operatorId, $name, $userIds, null, 'messaging.notice-group.created', function (string $name) use ($operatorId): NoticeGroup {
            return NoticeGroup::query()->create(['operator_id' => $operatorId, 'name' => $name]);
        });
    }

    /**
     * @param  list<string>  $userIds
     */
    public function update(NoticeGroup $group, string $name, array $userIds): NoticeGroup
    {
        return $this->persist($group->operator_id, $name, $userIds, $group->getKey(), 'messaging.notice-group.updated', function (string $name) use ($group): NoticeGroup {
            // Gone while this save waited for the lock: a 404, not a foreign-key 500.
            if (! NoticeGroup::query()->whereKey($group->getKey())->exists()) {
                throw (new ModelNotFoundException)->setModel(NoticeGroup::class, [$group->getKey()]);
            }

            $group->update(['name' => $name]);

            return $group;
        });
    }

    /**
     * @param  list<string>  $userIds
     * @param  callable(string): NoticeGroup  $write
     */
    private function persist(string $operatorId, string $name, array $userIds, ?string $ignoreId, string $action, callable $write): NoticeGroup
    {
        $userIds = array_values(array_unique($userIds));

        try {
            return DB::transaction(function () use ($operatorId, $name, $userIds, $ignoreId, $action, $write): NoticeGroup {
                // Validation runs under the lock: two saves of "Technik" and
                // "technik" cannot both pass the name check.
                $this->serialiseNoticeChains($operatorId);

                $group = $write($this->validate($operatorId, $name, $userIds, $ignoreId));

                DB::table('messaging_notice_group_members')->where('group_id', $group->getKey())->delete();
                DB::table('messaging_notice_group_members')->insert(array_map(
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

        $taken = NoticeGroup::query()
            ->where('operator_id', $operatorId)
            ->whereRaw('lower(name) = lower(?)', [$name])
            ->when($ignoreId, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages(['name' => __('A group with this name exists already.')]);
        }

        if (count($userIds) > self::MAX_MEMBERS) {
            throw ValidationException::withMessages(['userIds' => __('At most :max people.', ['max' => self::MAX_MEMBERS])]);
        }

        if (array_diff($userIds, array_keys($this->directory->namesFor($userIds))) !== []) {
            throw ValidationException::withMessages(['userIds' => __('Pick existing accounts.')]);
        }

        return $name;
    }
}
