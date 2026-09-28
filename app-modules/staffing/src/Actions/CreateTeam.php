<?php

declare(strict_types=1);

namespace Konventix\Staffing\Actions;

use Konventix\Staffing\Models\EventSummary;
use Konventix\Staffing\Models\Team;

/**
 * Creates a team at an event. The brand comes from the event's read model,
 * never from ambient context (ADR-0010).
 */
final class CreateTeam
{
    public function handle(EventSummary $event, string $name, ?string $area, bool $requiresApproval): Team
    {
        $team = new Team([
            'event_id' => $event->event_id,
            'name' => $name,
            'area' => $area,
            'requires_approval' => $requiresApproval,
        ]);
        $team->forceFill(['brand_id' => $event->brand_id])->save();

        return $team;
    }
}
