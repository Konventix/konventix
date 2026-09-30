<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Konventix\Competition\Board\Broadcasting\BoardChannel;
use Konventix\Platform\Realtime\OperatorReverbApp;

/**
 * "The board of this event changed" (board design §6): a version and
 * nothing else — the page refetches the JSON endpoint when it sees a
 * version newer than its own.
 *
 * Queued (`ShouldBroadcast`, #374 D-RVB-05): the request that changed the
 * board never waits on Reverb, and a Reverb outage fails the queue job, not
 * the write. Sent only through `BoardPingCoalescer`, once per event per
 * request or job. It goes out on the operator console's own Reverb
 * connection (ADR-0025 amendment), the one the console subscribed with,
 * whatever brand the worker restored — or on the default connection where
 * this deployment does not broadcast through Reverb.
 */
final readonly class CompetitionBoardChanged implements ShouldBroadcast
{
    public function __construct(
        public string $eventId,
        public int $version,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel(BoardChannel::nameFor($this->eventId));
    }

    /**
     * @return list<string|null>
     */
    public function broadcastConnections(): array
    {
        $connection = OperatorReverbApp::broadcastConnection(config());

        // Reverb is the broadcaster but there is no operator app (no APP_KEY):
        // nobody can subscribe, and the default connection would be whichever
        // brand app is ambient on the worker. Send nothing.
        if ($connection === null && config('broadcasting.default') === 'reverb') {
            return [];
        }

        return [$connection];
    }

    public function broadcastAs(): string
    {
        return 'competition.board.changed';
    }

    /**
     * @return array{version: int}
     */
    public function broadcastWith(): array
    {
        return ['version' => $this->version];
    }
}
