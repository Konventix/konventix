<?php

declare(strict_types=1);

namespace Konventix\Messaging\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Messaging\Actions\Concerns\ChecksNoticeChainOperator;
use Konventix\Messaging\Actions\Concerns\SerialisesNoticeChainEdits;
use Konventix\Messaging\Enums\Permission;
use Konventix\Messaging\Models\NoticeGroup;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Deletes a notice group (#649 AP3). The cascading foreign keys remove its
 * members and take it out of every stage that used it, in every type's
 * chain; a stage left without a target stays, and the page warns about it.
 * Under the same lock as the chain save, so a save that names the group
 * never meets a half-gone one.
 */
final class DeleteNoticeGroup implements AuthorizesRows, AuthorizingAction
{
    use ChecksNoticeChainOperator;
    use SerialisesNoticeChainEdits;

    public function __construct(private readonly AuditRecorder $audit) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageNoticeChains;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActForOperator($actor, $this->operatorOfGroup($arguments));
    }

    public function handle(NoticeGroup $group): void
    {
        DB::transaction(function () use ($group): void {
            $this->serialiseNoticeChains($group->operator_id);

            // A second delete that waited for the lock finds nothing to do.
            if (! NoticeGroup::query()->whereKey($group->getKey())->exists()) {
                return;
            }

            $stages = DB::table('messaging_chain_stage_groups')->where('group_id', $group->getKey())->count();

            $group->delete();

            $this->audit->record(
                action: 'messaging.notice-group.deleted',
                subjectId: $group->getKey(),
                context: ['operator_id' => $group->operator_id, 'stages' => $stages],
            );
        });
    }
}
