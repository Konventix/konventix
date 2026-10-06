<?php

declare(strict_types=1);

namespace Konventix\Competition\Desk\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Konventix\Competition\Desk\Broadcasting\DeskChannel;
use Konventix\Platform\Realtime\OperatorReverbApp;

/**
 * "A room of this competition changed" for the desk inbox (spec A7.2): which
 * room, no text and no author — the page refetches its list and, when it is
 * the open room, the room's lines. Queued like `CompetitionBoardChanged`, on
 * the operator console's Reverb connection.
 */
final readonly class DeskRoomChanged implements ShouldBroadcast
{
    public function __construct(
        public string $competitionId,
        public string $roomId,
        public string $kind,
        public string $subjectId,
        public string $at,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel(DeskChannel::nameFor($this->competitionId));
    }

    /**
     * @return list<string|null>
     */
    public function broadcastConnections(): array
    {
        $connection = OperatorReverbApp::broadcastConnection(config());

        if ($connection === null && config('broadcasting.default') === 'reverb') {
            return [];
        }

        return [$connection];
    }

    public function broadcastAs(): string
    {
        return 'desk.room.changed';
    }

    /**
     * @return array{roomId: string, kind: string, subjectId: string, at: string}
     */
    public function broadcastWith(): array
    {
        return ['roomId' => $this->roomId, 'kind' => $this->kind, 'subjectId' => $this->subjectId, 'at' => $this->at];
    }
}
