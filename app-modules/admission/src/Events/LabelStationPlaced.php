<?php

declare(strict_types=1);

namespace Konventix\Admission\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * An operator moved a label station (#655, D-BDG-13): the whole event, all
 * lanes of a door, or one lane. Which labels it receives follows from this.
 */
final readonly class LabelStationPlaced implements AuditableEvent
{
    public function __construct(
        public string $stationId,
        public string $eventId,
        public string $brandId,
        public ?string $actorUserId,
        public string $label,
        public ?string $checkpointId,
        public ?string $laneId,
        public ?string $previousCheckpointId,
        public ?string $previousLaneId,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'admission.label-station.placed',
            subjectId: $this->stationId,
            brandId: $this->brandId,
            actorUserId: $this->actorUserId,
            context: [
                'label' => $this->label,
                'event_id' => $this->eventId,
                'checkpoint_id' => $this->checkpointId,
                'lane_id' => $this->laneId,
                'previous_checkpoint_id' => $this->previousCheckpointId,
                'previous_lane_id' => $this->previousLaneId,
            ],
        );
    }
}
