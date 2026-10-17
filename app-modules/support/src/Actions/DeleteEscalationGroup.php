<?php

declare(strict_types=1);

namespace Konventix\Support\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Support\Actions\Concerns\SerialisesEscalationEdits;
use Konventix\Support\Models\SupportEscalationGroup;

/**
 * Deletes an escalation group (#495). The cascading foreign keys remove its
 * members and take it out of every stage that used it; a stage left without
 * a target stays, and the settings page warns about it. Under the same lock
 * as the stage save, so a save that names the group never meets a half-gone
 * one.
 */
final class DeleteEscalationGroup
{
    use SerialisesEscalationEdits;

    public function __construct(private readonly AuditRecorder $audit) {}

    public function handle(SupportEscalationGroup $group): void
    {
        DB::transaction(function () use ($group): void {
            $this->serialiseEscalation($group->operator_id);

            // A second delete that waited for the lock finds nothing to do.
            if (! SupportEscalationGroup::query()->whereKey($group->getKey())->exists()) {
                return;
            }

            $stages = DB::table('support_escalation_stage_groups')->where('group_id', $group->getKey())->count();

            $group->delete();

            $this->audit->record(
                action: 'support.escalation-group.deleted',
                subjectId: $group->getKey(),
                context: ['operator_id' => $group->operator_id, 'stages' => $stages],
            );
        });
    }
}
