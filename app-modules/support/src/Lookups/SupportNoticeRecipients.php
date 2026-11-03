<?php

declare(strict_types=1);

namespace Konventix\Support\Lookups;

use Konventix\Messaging\Notices\NoticeProgress;
use Konventix\Messaging\Notices\NoticeReach;
use Konventix\Support\Models\SupportRequest;
use Konventix\Support\Notices\RequestNoticeSubject;

/**
 * Who hears about a reporter's reply (D-ESC-06): the assignee if there is
 * one, otherwise everybody the escalation has notified so far. Nobody
 * outside the reached stages and the assignee. Both are filtered through
 * the people who can still see the request: an assignee or a notified member
 * who lost access since is left out, and an assignee who no longer qualifies
 * hands the reply to the reached stages.
 *
 * The reached stages are the request's notice on Messaging's chains (#649
 * AP4): Messaging answers how far it has come (`NoticeReach`), Support never
 * reads its tables (ADR-0004).
 *
 * While a delayed stage 1 is still pending nobody has been notified yet, and
 * nobody is paged early: the reply waits for the stage like the request does.
 *
 * A request whose chain reached no stage at all — it predates the
 * escalation (it already notified every triage holder when it opened), or a
 * reaction stopped the chain before stage 1 — falls back to stage 1's
 * members who can still see it: silence there would lose the reporter's
 * reply, and stage 1 is the smallest group that is certain to be a real
 * first responder.
 */
final class SupportNoticeRecipients
{
    public function __construct(
        private readonly NoticeReach $reach,
        private readonly RequestViewers $viewers,
    ) {}

    /**
     * @return list<string>
     */
    public function for(SupportRequest $request): array
    {
        $progress = $this->progressOf($request);
        $viewers = $this->viewers->forBrand($request->filed_on_brand_id, $progress?->operatorId);

        if ($request->assigned_to_user_id !== null && in_array($request->assigned_to_user_id, $viewers, true)) {
            return [$request->assigned_to_user_id];
        }

        if ($progress !== null && $progress->hasReachedAStage()) {
            return array_values(array_intersect($progress->notifiedUserIds, $viewers));
        }

        if ($progress !== null && $progress->awaitsFirstStage()) {
            return [];
        }

        return array_values(array_intersect(
            $this->reach->firstStageUserIds(RequestNoticeSubject::TYPE, $request->filed_on_brand_id, $progress?->operatorId),
            $viewers,
        ));
    }

    /** A stage 1 with a delay or a night pause is armed but has not fired yet. */
    public function awaitsFirstStage(SupportRequest $request): bool
    {
        return $this->progressOf($request)?->awaitsFirstStage() ?? false;
    }

    private function progressOf(SupportRequest $request): ?NoticeProgress
    {
        return $this->reach->progressOf(RequestNoticeSubject::TYPE, RequestNoticeSubject::SUBJECT_TYPE, (string) $request->getKey());
    }
}
