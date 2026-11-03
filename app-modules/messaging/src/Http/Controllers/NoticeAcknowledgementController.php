<?php

declare(strict_types=1);

namespace Konventix\Messaging\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Messaging\Actions\AcknowledgeNotice;
use Konventix\Messaging\Data\NotificationData;
use Konventix\Messaging\Models\InboxNotification;
use Konventix\Messaging\Models\Notice;
use Konventix\Messaging\Notices\NoticeLinks;
use Konventix\Messaging\Notices\NoticeStates;
use Konventix\Messaging\Notices\NoticeTypeRegistry;
use Konventix\Messaging\Queries\InboxQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * "I've got it" (D-NTF-04), from the three places a recipient meets a
 * notice.
 *
 * - **The mail**: a signed link per recipient (`NoticeLinks`). The GET only
 *   shows the notice and the button — a mail scanner that opens every link
 *   acknowledges nothing — and the button POSTs to a signed twin with the
 *   same expiry, dispatched as `messaging:acknowledge-link` for the account
 *   the signature names. An expired or altered link is a 403 from
 *   `signed:relative` before anything here runs.
 * - **The inbox**: the row is found through `InboxQuery` (somebody else's
 *   row is a 404), its notice through the delivery log; JSON for the bell,
 *   a redirect for the inbox page.
 * - **The timeline**: the signed-in person, by notice id.
 *
 * Whoever acknowledges must be able to see the subject (`AcknowledgeNotice`
 * authorizes); a second acknowledgement is no error and changes nothing.
 */
final class NoticeAcknowledgementController
{
    public function show(Request $request, Notice $notice, string $user, NoticeStates $states, NoticeTypeRegistry $types): Response
    {
        $expires = (int) $request->query('expires');

        return Inertia::render('notices/Acknowledge', [
            'notice' => [
                'title' => $this->titleOf($notice, $types),
                'type' => $types->has($notice->notice_type) ? __($types->get($notice->notice_type)->label) : $notice->notice_type,
                'url' => is_string($notice->payload['url'] ?? null) ? $notice->payload['url'] : null,
                'raisedAt' => ($notice->created_at ?? now())->toIso8601String(),
            ],
            'state' => $states->stateFor($notice, $user),
            'acknowledgeUrl' => url()->temporarySignedRoute(
                NoticeLinks::ACKNOWLEDGE_STORE_ROUTE,
                $expires > 0 ? $expires : now()->addMinutes(5),
                ['notice' => (string) $notice->getKey(), 'user' => $user],
                absolute: false,
            ),
        ]);
    }

    public function store(Notice $notice, string $user, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->as(Actor::system('messaging:acknowledge-link'))->dispatch(AcknowledgeNotice::class, $notice, $user, 'mail');

        return back();
    }

    public function acknowledge(Request $request, Notice $notice, ActionDispatcher $dispatcher, NoticeStates $states): JsonResponse|RedirectResponse
    {
        $userId = (string) $request->user()?->getAuthIdentifier();

        /** @var Notice $acknowledged */
        $acknowledged = $dispatcher->dispatch(AcknowledgeNotice::class, $notice, $userId, 'timeline');

        return $request->wantsJson()
            ? response()->json($states->stateFor($acknowledged, $userId))
            : back();
    }

    public function acknowledgeFromInbox(Request $request, string $notification, ActionDispatcher $dispatcher, NoticeStates $states): JsonResponse|RedirectResponse
    {
        $userId = (string) $request->user()?->getAuthIdentifier();

        /** @var InboxNotification $row */
        $row = $dispatcher->query(InboxQuery::class, InboxQuery::ALL)->whereKey($notification)->firstOrFail();
        $notice = $states->noticesFor([$row])[(string) $row->getKey()] ?? abort(404);

        /** @var Notice $acknowledged */
        $acknowledged = $dispatcher->dispatch(AcknowledgeNotice::class, $notice, $userId, 'inbox');

        return $request->wantsJson()
            ? response()->json(NotificationData::ofModel($row, $states->stateFor($acknowledged, $userId)))
            : back();
    }

    private function titleOf(Notice $notice, NoticeTypeRegistry $types): string
    {
        $title = $notice->payload['summaryLine'] ?? $notice->payload['title'] ?? null;

        if (! is_string($title) || $title === '') {
            return $types->has($notice->notice_type) ? __($types->get($notice->notice_type)->label) : $notice->notice_type;
        }

        $params = $notice->payload['titleParams'] ?? [];

        return __($title, is_array($params) ? array_filter($params, is_scalar(...)) : []);
    }
}
