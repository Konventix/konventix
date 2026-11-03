<?php

declare(strict_types=1);

namespace Konventix\Messaging\Notices;

/**
 * One stage as the tick sends it: its timing and the people its targets
 * mean for one notice right now. `onCallUserIds` are kept apart from the
 * others so a gap in the roster (D-NTF-11) can be told from a stage whose
 * members could not see the notice.
 */
final readonly class ResolvedChainStage
{
    /**
     * @param  list<string>  $userIds  named people, group members, role and capability holders, operator admins
     * @param  list<string>  $onCallUserIds
     */
    public function __construct(
        public int $position,
        public int $delayMinutes,
        public bool $pauseAtNight,
        public array $userIds,
        public bool $includesOnCall = false,
        public array $onCallUserIds = [],
    ) {}

    /**
     * @return list<string>
     */
    public function everyone(): array
    {
        return array_values(array_unique([...$this->userIds, ...$this->onCallUserIds]));
    }
}
