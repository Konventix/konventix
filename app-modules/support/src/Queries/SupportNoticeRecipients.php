<?php

declare(strict_types=1);

namespace Konventix\Support\Queries;

use Konventix\Support\Models\SupportRequest;

/**
 * Who hears about a reporter's reply (D-ESC-06): the assignee if there is
 * one, otherwise everybody the escalation has notified so far. Nobody
 * outside the reached stages and the assignee. Both are filtered through
 * the people who can still see the request: an assignee or a notified member
 * who lost access since is left out, and an assignee who no longer qualifies
 * hands the reply to the reached stages.
 *
 * While a delayed stage 1 is still pending nobody has been notified yet, and
 * nobody is paged early: the reply waits for the stage like the request does.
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
        $viewers = $this->viewers->forBrand($request->filed_on_brand_id);

        if ($request->assigned_to_user_id !== null && in_array($request->assigned_to_user_id, $viewers, true)) {
            return [$request->assigned_to_user_id];
        }

        $rows = $request->escalations()->get(['notified_user_ids']);

        if ($rows->isEmpty()) {
            if ($request->awaitsFirstStage()) {
                return [];
            }

            $stageOne = $this->stages->stageFor($request, 1);

            return $stageOne === null
                ? []
                : array_values(array_intersect($stageOne->userIds, $viewers));
        }

        $ids = [];

        foreach ($rows as $row) {
            $ids = [...$ids, ...$row->notified_user_ids];
        }

        return array_values(array_intersect(array_unique($ids), $viewers));
    }
}
