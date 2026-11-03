<?php

declare(strict_types=1);

namespace Konventix\Support\Actions\Concerns;

use Konventix\Messaging\Notices\StopNoticeClocks;
use Konventix\Support\Models\SupportRequest;
use Konventix\Support\Notices\RequestNoticeSubject;

/**
 * A reaction stops the escalation (D-ESC-05, design 2026-10-15 §5.4): the
 * Action that records one — seen or any state change, an assignment, an
 * orga message — stops the clock of the request's notice on Messaging's
 * chain in its own transaction (#649 AP4), so a request seen at 09:59 does
 * not show a stage due at 10:00. The chain re-checks the reaction under its
 * own lock before every stage anyway; this keeps the pending time honest in
 * between. A reopen does not restart anything (D-ESC-10): the notice is
 * raised once per request.
 */
trait StopsTheEscalation
{
    private function stopEscalation(SupportRequest $request): void
    {
        app(StopNoticeClocks::class)->handle(RequestNoticeSubject::SUBJECT_TYPE, (string) $request->getKey());
    }
}
