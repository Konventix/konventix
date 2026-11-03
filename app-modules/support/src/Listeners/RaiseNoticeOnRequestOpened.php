<?php

declare(strict_types=1);

namespace Konventix\Support\Listeners;

use Illuminate\Support\Facades\Log;
use Konventix\Messaging\Notices\NoticeRequest;
use Konventix\Messaging\Notices\RaiseNotice;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Support\Events\SupportRequestOpened;
use Konventix\Support\Models\SupportRequest;
use Konventix\Support\Notices\RequestNotices;
use Konventix\Support\Notices\RequestNoticeSubject;
use Throwable;

/**
 * The operators' half of `SupportRequestOpened` (design §7): the request's
 * escalation, now one notice on Messaging's chains (#649 AP4, D-NTF-01).
 * Stage 1 goes out at once when it is due now, otherwise the chain's clock
 * is armed and `messaging:advance-notices` sends it; who stage 1 is —
 * configured people or the default chain of D-ESC-08 — is Messaging's
 * business, asked of `RequestNoticeSubject` for viewers and reactions.
 *
 * The notice counts from the request's creation (`occurredAt`, D-ESC-03
 * "ab Eingang"), not from when this listener ran, and its dedupe key is the
 * request: it is raised once, however often the event is delivered
 * (D-ESC-10).
 *
 * Nothing that goes wrong here fails the report. A stage 1 that fails is
 * re-armed by Messaging for the tick; a raise that fails as a whole is
 * logged. Dispatched as `support:escalate-on-open` (ADR-0015); the
 * dispatcher and the payload builder are resolved in `handle()`
 * (`.ai/rules/listeners.md`).
 */
final class RaiseNoticeOnRequestOpened
{
    public function handle(SupportRequestOpened $event): void
    {
        $request = SupportRequest::query()->whereKey($event->requestId)->first();

        if ($request === null) {
            return;
        }

        try {
            app(ActionDispatcher::class)
                ->as(Actor::system('support:escalate-on-open'))
                ->dispatch(RaiseNotice::class, new NoticeRequest(
                    typeKey: RequestNoticeSubject::TYPE,
                    brandId: $request->filed_on_brand_id,
                    subjectType: RequestNoticeSubject::SUBJECT_TYPE,
                    subjectId: (string) $request->getKey(),
                    dedupeKey: RequestNoticeSubject::dedupeKey((string) $request->getKey()),
                    payload: app(RequestNotices::class)->raised($request),
                    occurredAt: $request->created_at,
                ));
        } catch (Throwable $exception) {
            Log::error('The notice for a new support request could not be raised; nobody is paged for it.', [
                'request_id' => (string) $request->getKey(),
                'reason' => $exception->getMessage(),
            ]);
        }
    }
}
