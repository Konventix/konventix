<?php

declare(strict_types=1);

namespace Konventix\Support\Queries;

use Konventix\Support\Models\SupportRequest;

/**
 * Who hears about a reporter's reply (D-ESC-06): the assignee if there is
 * one, otherwise everybody the escalation has notified so far. Nobody
 * outside the reached stages and the assignee.
 *
 * A request with no escalation row at all predates the release (it already
 * notified every triage holder when it opened). Silence there would lose the
 * reporter's reply, so stage 1's members who can still see it stand in - the
 * smallest group that is certain to be a real first responder.
 */
final class SupportNoticeRecipients
{
    public function __construct(
        private readonly EscalationStages $stages,
        private readonly RequestViewers $viewers,
    ) {}

    /**
     * @return list<string>
     */
    public function for(SupportRequest $request): array
    {
        if ($request->assigned_to_user_id !== null) {
            return [$request->assigned_to_user_id];
        }

        $rows = $request->escalations()->get(['notified_user_ids']);

        if ($rows->isEmpty()) {
            $stageOne = $this->stages->stageFor($request, 1);

            return $stageOne === null
                ? []
                : array_values(array_intersect($stageOne->userIds, $this->viewers->forBrand($request->filed_on_brand_id)));
        }

        $ids = [];

        foreach ($rows as $row) {
            $ids = [...$ids, ...$row->notified_user_ids];
        }

        return array_values(array_unique($ids));
    }
}
