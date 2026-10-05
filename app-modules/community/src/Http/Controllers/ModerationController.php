<?php

declare(strict_types=1);

namespace Konventix\Community\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Community\Actions\LockRoom;
use Konventix\Community\Actions\MuteParticipant;
use Konventix\Community\Actions\RemoveMessage;
use Konventix\Community\Actions\UnlockRoom;
use Konventix\Community\Actions\UnmuteParticipant;
use Konventix\Community\Data\MuteData;
use Konventix\Community\Models\Room;
use Konventix\Community\Providers\CommunityServiceProvider;
use Konventix\Community\Queries\ModerationMessagesQuery;
use Konventix\Community\Queries\ModerationRoomQuery;
use Konventix\Community\Rooms\ModerationDesk;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Modules\ModuleInactiveInConsole;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * Operator console: one event's shoutbox desk (design §8, ADR-0029) — the
 * mute list, the lock switch and the latest lines.
 * Console copy, so English (ADR-0001).
 *
 * **Capability, not admission** (D-COM-04, spec §6). Dispatcher-only
 * (spec 0.21.0 D1): every method opens with `ModerationRoomQuery`, which
 * declares `ModerateCommunity` — so a console user without it is told 403
 * before anything is looked up — and the writes are the moderator Actions,
 * whose `authorize()` asks `RoomAccess::mayModerate()`. Nothing about the
 * person beyond that: an organizer at a desk who was never scanned in must
 * still be able to act, so nothing here asks `ActiveEventContext` and
 * nothing reads `community_event_presence` (ADR-0067 decision 2).
 *
 * **The admin host resolves no brand** (ADR-0029), so the module gate
 * cannot be route middleware and every read escapes `BrandScope`. The brand
 * is the room's own: `community_rooms` is unique on the subject, so an
 * event id names at most one room, and `ModuleGate::isActiveForBrand()`
 * with that room's brand is what makes a brand with `community` off find no
 * desk (ADR-0003) — `AgendaAdminController`'s division. The room's brand
 * must also belong to this admin host's operator (`ensureReachable()`).
 *
 * **The console never creates a room.** It knows the event only by the id
 * in its URL — Community keeps no event read model — so it has no brand to
 * create one under. An event whose wall nobody has opened yet renders an
 * empty desk, and the writes 404 until a participant's first read creates
 * the room (spec §4.1).
 *
 * `{event}` is a plain ULID string: this module may not import Event's
 * model for implicit binding (ADR-0004).
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class ModerationController
{
    public function show(string $event, ActionDispatcher $dispatcher, ModerationDesk $desk): Response
    {
        $room = $this->find($dispatcher, $event);

        if ($room !== null) {
            $this->ensureReachable($room);
        }

        return Inertia::render('admin/community/Shoutbox', [
            'desk' => $desk->for($event, $room),
        ]);
    }

    /**
     * Readable, not writable, and reversible (spec §6). The reason is the
     * desk's own note; participants read `ShoutboxWriteException::roomLocked()`.
     */
    public function lock(Request $request, string $event, ActionDispatcher $dispatcher): RedirectResponse
    {
        $room = $this->room($dispatcher, $event);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:'.LockRoom::MAX_REASON_LENGTH],
        ]);

        $reason = $validated['reason'] ?? null;

        $dispatcher->dispatch(LockRoom::class, $room, $this->moderatorId($request), is_string($reason) ? $reason : null);

        return $this->done($event, __('Wall locked.'));
    }

    public function unlock(string $event, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->dispatch(UnlockRoom::class, $this->room($dispatcher, $event));

        return $this->done($event, __('Wall unlocked.'));
    }

    /**
     * A tombstone with a reason (spec §4.2); the room is told only that the
     * line is gone (`ShoutboxMessageRemoved::broadcastWith()`).
     */
    public function remove(Request $request, string $event, string $message, ActionDispatcher $dispatcher): RedirectResponse
    {
        $room = $this->room($dispatcher, $event);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:'.RemoveMessage::MAX_REASON_LENGTH],
        ]);

        $line = $dispatcher->query(ModerationMessagesQuery::class, $room)->findOrFail($message);

        $dispatcher->dispatch(RemoveMessage::class, $line, $this->moderatorId($request), (string) $validated['reason']);

        return $this->done($event, __('Line removed.'));
    }

    /**
     * D-COM-08: timed, reason required, shown to the muted person. The input
     * is `MuteData::from($request)`, so the reason's `MAX_REASON_LENGTH` and
     * the minutes' bounds are enforced at the form — a 256-character reason
     * comes back as a field error, not as `MuteParticipant`'s exception.
     */
    public function mute(Request $request, string $event, string $user, ActionDispatcher $dispatcher): RedirectResponse
    {
        $room = $this->room($dispatcher, $event);
        $data = MuteData::from($request);

        $dispatcher->dispatch(MuteParticipant::class, $room, $user, $this->moderatorId($request), $data->reason, $data->minutes);

        return $this->done($event, __('Participant muted.'));
    }

    public function unmute(string $event, string $user, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->dispatch(UnmuteParticipant::class, $this->room($dispatcher, $event), $user);

        return $this->done($event, __('Mute lifted.'));
    }

    /**
     * Through the Query first, so an admin without `ModerateCommunity` is
     * told 403 before anything is looked up — the order the gate checks
     * at the top of every method gave before 0.21.0.
     */
    private function find(ActionDispatcher $dispatcher, string $event): ?Room
    {
        return $dispatcher->query(ModerationRoomQuery::class, $event)->first();
    }

    /**
     * The room a write acts on, or a 404 — for an event with no room yet,
     * for one on another operator's brand, and for one whose brand has
     * `community` switched off.
     */
    private function room(ActionDispatcher $dispatcher, string $event): Room
    {
        $room = $this->find($dispatcher, $event) ?? abort(404);

        $this->ensureReachable($room);

        return $room;
    }

    /**
     * Two things the room lookup cannot say by itself, because it finds the
     * room by event id across every brand of the installation:
     *
     * 1. **the room's brand is one this console user may see**
     *    (`ConsoleScope`, #163: every brand of the admin host's operator for
     *    an operator user, the brands they hold a role on for a brand user)
     *    — without this a moderator of operator Y, or of one brand, who knew
     *    another brand's event id could read its queue and act on its wall;
     * 2. `community` is active for that brand (ADR-0003) — the admin host
     *    resolves no brand for the route middleware to gate on.
     *
     * Both answer 404: a wall this desk may not see is a wall it does not
     * know about.
     */
    private function ensureReachable(Room $room): void
    {
        abort_unless(app(ConsoleScope::class)->allows($room->brand_id), 404);

        // In scope, but Community is off for the brand: the console's
        // "module not enabled" page, still a 404 (#420).
        throw_unless(
            app(ModuleGate::class)->isActiveForBrand(CommunityServiceProvider::moduleName(), $room->brand_id),
            new ModuleInactiveInConsole(CommunityServiceProvider::moduleName()),
        );
    }

    private function moderatorId(Request $request): string
    {
        return (string) ($request->user() ?? abort(401))->getAuthIdentifier();
    }

    private function done(string $event, string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return to_route('admin.events.shoutbox.show', $event);
    }
}
