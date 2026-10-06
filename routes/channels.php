<?php

declare(strict_types=1);

use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Support\Facades\Broadcast;
use Konventix\Community\Broadcasting\RoomChannel;
use Konventix\Competition\Board\Broadcasting\BoardChannel;
use Konventix\Competition\Desk\Broadcasting\DeskChannel;
use Konventix\Identity\Models\User;
use Konventix\Platform\Realtime\OperatorReverbApp;

/*
 * Channel registration is host-level, because this is the file
 * `bootstrap/app.php` hands to `withBroadcasting()` and the only place the
 * application loads channel patterns from. What a module owns is the
 * *decision*: a module-owned channel registers its pattern here and points
 * at a class in the module, so that no module's access rule is written into
 * this file. Community's chat is the first of those (Competition's board
 * will be the next).
 *
 * The channel name below matches Notifiable::broadcastChannel() — the FQCN
 * with dots — which is where database notifications broadcast by default,
 * and is what the messaging bell's `NotificationReceived` broadcasts on.
 */
Broadcast::channel('Konventix.Identity.Models.User.{id}', function (User $user, string $id): bool {
    return $user->getKey() === $id;
});

/*
 * The event shoutbox's private per-room channel (design §8, ADR-0067).
 * `RoomChannel::join()` is the gate and its docblock is the reasoning:
 * admission to the room's event through Platform's `ActiveEventContext`
 * (Admission's own answer, ADR-0004), or `community.moderate-community` for
 * the desk — never Community's own `community_event_presence` badge, which
 * is displayed and never enforced (ADR-0067 decision 2).
 */
Broadcast::channel(RoomChannel::PATTERN, RoomChannel::class);

/*
 * The competition board's per-event channel (board design §6, #374).
 * `BoardChannel::join()` is the gate: `ViewCompetitions`, the event's brand
 * inside the console scope, and `competition` on for it.
 *
 * Registered on the operator console's own connection only (ADR-0025
 * amendment): the console joins it through `POST /admin/broadcasting/auth`
 * (`ConsoleBroadcastAuthController`), and `CompetitionBoardChanged` is
 * broadcast on the same connection. A brand host's `/broadcasting/auth`
 * therefore refuses it, as it always did. No APP_KEY, no operator
 * connection, nothing to register (`OperatorReverbApp`).
 *
 * The desk inbox's `competition-desk.{competitionId}` (`DeskChannel`, 0.21.0
 * spec A7.2) is registered next to it, on the same connection and for the
 * same reasons.
 *
 * Do not `Broadcast::purge('reverb-operator')` or `forgetDrivers()` after
 * boot: the registration lives on the built driver and is lost with it (the
 * #346 trap); nothing registers it again.
 */
if (config()->has('broadcasting.connections.'.OperatorReverbApp::CONNECTION)) {
    $operatorBroadcaster = Broadcast::connection(OperatorReverbApp::CONNECTION);

    if ($operatorBroadcaster instanceof Broadcaster) {
        $operatorBroadcaster->channel(BoardChannel::PATTERN, BoardChannel::class);
        // The desk inbox's per-competition channel (0.21.0 spec A7.2).
        $operatorBroadcaster->channel(DeskChannel::PATTERN, DeskChannel::class);
    }
}
