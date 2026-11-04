<?php

declare(strict_types=1);

namespace Konventix\Admission\Labels;

/**
 * The system actor every label-station API request runs as (ADR-0015, as the
 * entrance devices do with `EntranceDeviceActor`): a station is neither a user
 * nor an API token; the station row travels as an argument and is what scopes
 * the Actions.
 */
final class LabelStationActor
{
    public const string NAME = 'admission:label-station';
}
