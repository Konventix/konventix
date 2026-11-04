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
     * The version of the station API (label-station#4). Fields are only ever
     * added within a version; a change that breaks a client raises it. A
     * client older than this field (0.38.0) never sees it and needs none.
     */
    public const int API_VERSION = 1;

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
            'api_version' => self::API_VERSION,
        ];
    }
}
