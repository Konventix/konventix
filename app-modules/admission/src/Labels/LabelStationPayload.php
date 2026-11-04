<?php

declare(strict_types=1);

namespace Konventix\Admission\Labels;

use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Models\LabelStation;

/**
 * The `station` object of the label station API (#655): the station's own
 * facts and the event's name from Admission's read model, for the station's
 * brand only.
 */
final class LabelStationPayload
{
    public const int POLL_SECONDS = 2;

    /**
     * @return array<string, mixed>
     */
    public function of(LabelStation $station): array
    {
        $name = EventSummary::withoutBrandScope()
            ->where('brand_id', $station->brand_id)
            ->where('event_id', $station->event_id)
            ->value('name');

        return [
            'id' => $station->id,
            'label' => $station->label,
            'event' => ['id' => $station->event_id, 'name' => is_string($name) && $name !== '' ? $name : $station->event_id],
            'rotate' => $station->rotate,
            'poll_seconds' => self::POLL_SECONDS,
        ];
    }
}
