<?php

declare(strict_types=1);

namespace Konventix\Messaging\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Messaging\Actions\ArchiveNotification;
use Konventix\Messaging\Actions\ArchiveReadNotifications;
use Konventix\Messaging\Actions\MarkAllNotificationsRead;
use Konventix\Messaging\Actions\MarkNotificationRead;
use Konventix\Messaging\Actions\UnarchiveNotification;
use Konventix\Messaging\Data\NotificationData;
use Konventix\Messaging\Models\InboxNotification;
use Konventix\Messaging\Notices\NoticeStates;
use Konventix\Messaging\Queries\InboxQuery;
use Konventix\Platform\Authorization\ActionDispatcher;

/**
 * The in-app inbox (ADR-0041 point 6), in two shapes for two readers.
 *
 * The bell lives in the persistent layout and fetches plain JSON once per
 * browser page load (lessons-from-lancore #5: never on every request), then
 * stays current over Reverb — so `index()` is deliberately not an Inertia
 * page. `page()` is the inbox a person opens: everything the bell's short
 * list leaves out, paginated.
 *
 * The inbox page lists the inbox; `?view=archive` the archive (#315). Archived
 * rows stay out of the bell's feed, the page's inbox view and the unread
 * count.
 *
 * The write endpoints answer both: JSON for the bell's `fetch`, a
 * redirect back for the page's Inertia visit. `InboxQuery` decides which
 * rows the host serves — the current brand's participant rows on a brand
 * host, the operator's own notices across its brands on the admin host
 * (bugfix round 2026-09-21, Task 9) — and a row is always found through it
 * first, so somebody else's row is a 404 before any Action runs (ADR-0015, R4).
 */
class NotificationsController
{
    private const LIMIT = 15;

    private const PER_PAGE = 25;

    public function index(Request $request, ActionDispatcher $dispatcher, NoticeStates $notices): JsonResponse
    {
        $notifications = $dispatcher->query(InboxQuery::class)
            ->latest()
            ->limit(self::LIMIT)
            ->get();

        // #649 AP3 (D-NTF-04): a row that is a notice carries its state.
        $states = $notices->forInbox($notifications, (string) $request->user()?->getAuthIdentifier());

        return response()->json([
            'unread' => $dispatcher->query(InboxQuery::class)
                ->whereNull('read_at')
                ->count(),
            'notifications' => $notifications
                ->map(fn (InboxNotification $notification): NotificationData => NotificationData::ofModel($notification, $states[(string) $notification->getKey()] ?? null))
                ->all(),
        ]);
    }

    /**
     * The inbox as a page. Read and unread together, newest first: an inbox
     * that hid what you had already read would make "what was that message
     * again?" unanswerable. `?view=archive` lists the archive instead, the
     * most recently archived first (#315).
     */
    public function page(Request $request, ActionDispatcher $dispatcher, NoticeStates $notices): Response|RedirectResponse
    {
        $view = $request->query('view') === 'archive' ? 'archive' : 'inbox';

        $query = $view === 'archive'
            ? $dispatcher->query(InboxQuery::class, InboxQuery::ARCHIVE)->orderByDesc('archived_at')->orderByDesc('id')
            : $dispatcher->query(InboxQuery::class)->latest();

        $notifications = $query->paginate(self::PER_PAGE)->withQueryString();

        // Archiving or restoring the last row of page N leaves that page empty;
        // the person lands back on the first page instead of an empty list.
        if ($notifications->isEmpty() && $notifications->currentPage() > 1) {
            return redirect()->route('notifications.index', $view === 'archive' ? ['view' => 'archive'] : []);
        }

        $states = $notices->forInbox($notifications->items(), (string) $request->user()?->getAuthIdentifier());

        return Inertia::render('notifications/Index', [
            'notifications' => $notifications->through(
                fn (InboxNotification $notification): NotificationData => NotificationData::ofModel($notification, $states[(string) $notification->getKey()] ?? null),
            ),
            'view' => $view,
            'unread' => $dispatcher->query(InboxQuery::class)
                ->whereNull('read_at')
                ->count(),
            'archived' => $dispatcher->query(InboxQuery::class, InboxQuery::ARCHIVE)->count(),
        ]);
    }

    public function read(Request $request, string $notification, ActionDispatcher $dispatcher): JsonResponse|RedirectResponse
    {
        // Found through the same scope the feed lists it in: a row this
        // host does not serve is a 404 here too, not a read.
        $row = $dispatcher->query(InboxQuery::class)
            ->whereKey($notification)
            ->firstOrFail();

        /** @var InboxNotification $updated */
        $updated = $dispatcher->dispatch(MarkNotificationRead::class, $row);

        return $request->wantsJson()
            ? response()->json(NotificationData::ofModel($updated))
            : back();
    }

    public function readAll(Request $request, ActionDispatcher $dispatcher): JsonResponse|RedirectResponse
    {
        $read = $dispatcher->dispatch(MarkAllNotificationsRead::class, (string) $request->user()->getKey());

        return $request->wantsJson()
            ? response()->json(['read' => $read])
            : back();
    }

    public function archive(Request $request, string $notification, ActionDispatcher $dispatcher): JsonResponse|RedirectResponse
    {
        // Found through the host's scope, archived rows included: a row this
        // host does not serve, or somebody else's, is a 404.
        $row = $dispatcher->query(InboxQuery::class, InboxQuery::ALL)
            ->whereKey($notification)
            ->firstOrFail();

        /** @var InboxNotification $updated */
        $updated = $dispatcher->dispatch(ArchiveNotification::class, $row);

        return $request->wantsJson()
            ? response()->json(NotificationData::ofModel($updated))
            : back();
    }

    public function unarchive(Request $request, string $notification, ActionDispatcher $dispatcher): JsonResponse|RedirectResponse
    {
        $row = $dispatcher->query(InboxQuery::class, InboxQuery::ALL)
            ->whereKey($notification)
            ->firstOrFail();

        /** @var InboxNotification $updated */
        $updated = $dispatcher->dispatch(UnarchiveNotification::class, $row);

        return $request->wantsJson()
            ? response()->json(NotificationData::ofModel($updated))
            : back();
    }

    public function archiveRead(Request $request, ActionDispatcher $dispatcher): JsonResponse|RedirectResponse
    {
        $archived = $dispatcher->dispatch(ArchiveReadNotifications::class, (string) $request->user()->getKey());

        return $request->wantsJson()
            ? response()->json(['archived' => $archived])
            : back();
    }
}
