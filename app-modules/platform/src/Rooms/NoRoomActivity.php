<?php

declare(strict_types=1);

namespace Konventix\Platform\Rooms;

/**
 * "Nobody can say" — the answer until Community binds the real reader
 * (the `singletonIf` default pattern of `PublicLegalTexts`).
 */
final class NoRoomActivity implements RoomActivity
{
    public function summaries(RoomSubjectKind $kind, string $brandId, array $subjectIds, string $viewerUserId): array
    {
        return [];
    }
}
