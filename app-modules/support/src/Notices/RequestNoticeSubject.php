<?php

declare(strict_types=1);

namespace Konventix\Support\Notices;

use Konventix\Messaging\Contracts\NoticeSubject;
use Konventix\Messaging\Notices\NoticeSubjectRef;
use Konventix\Support\Data\SupportNoticeData;
use Konventix\Support\Lookups\RequestViewers;
use Konventix\Support\Models\SupportRequest;

/**
 * A support request as Messaging's notice chains ask about it (#649 AP4,
 * D-NTF-01/-02): the escalation of #464 runs on Messaging's chains now, and
 * this is the part only Support can answer. Behaviour is unchanged
 * (D-ESC-01 … D-ESC-12).
 *
 * - **Viewers** (D-ESC-09): `RequestViewers` — the `support.view-requests`
 *   holders of the filing brand and of its operator, or the operator's
 *   console users for a console filing. The operator is the notice's, which
 *   Messaging resolved when the notice was raised (#483).
 * - **Reaction** (D-ESC-05): seen, assigned, an orga message, or a state
 *   other than `received` — `SupportRequest::hasReaction()`. A request that
 *   no longer exists (the retention purge) counts as reacted to, so its
 *   chain stops instead of retrying a payload that cannot be built.
 * - **Payload** (D-ESC-07): the `support.request-notice` payload of a new
 *   report, built fresh when the stage fires, so stage two says what stage
 *   one said.
 *
 * Read-only, called under the notice's row lock.
 */
final class RequestNoticeSubject implements NoticeSubject
{
    /** The notice type Support raises for a new request (D-NTF-02). */
    public const string TYPE = 'support.request-opened';

    /** What a request is, to Messaging (`messaging_notices.subject_type`). */
    public const string SUBJECT_TYPE = 'support_request';

    public function __construct(
        private readonly RequestViewers $viewers,
        private readonly RequestNotices $notices,
    ) {}

    /**
     * One notice per request, ever (D-ESC-10): a reopened request does not
     * raise a second one.
     */
    public static function dedupeKey(string $requestId): string
    {
        return 'request:'.$requestId;
    }

    public function viewers(string $operatorId, ?string $brandId): array
    {
        return $this->viewers->forBrand($brandId, $operatorId);
    }

    public function hasReaction(NoticeSubjectRef $subject): bool
    {
        $request = SupportRequest::query()->whereKey($subject->subjectId)->first();

        return $request === null || $request->hasReaction();
    }

    public function payload(NoticeSubjectRef $subject): SupportNoticeData
    {
        return $this->notices->opened(SupportRequest::query()->whereKey($subject->subjectId)->firstOrFail());
    }
}
