<?php

declare(strict_types=1);

namespace Konventix\Admission\Enums;

/**
 * What the Checkpoints tab suggests when a door's station and its pickup
 * switch disagree (D-ADM-09, interpretation I-CK1). Binding a door to a
 * pickup station does **not** switch `hands_over_pickups` on — the switch is
 * what the devices there are trusted with, the station is where the shop sends
 * guests (ADR-0087 point 10) — so the tab only points at the gap, and the
 * first hint offers the one click.
 */
enum CheckpointPickupHint: string
{
    /** The door stands at a pickup station but its devices may not hand over pickups. */
    case StationWithoutSwitch = 'station_without_switch';

    /** The door's devices hand over pickups, but it stands at no pickup station of the plan. */
    case SwitchWithoutStation = 'switch_without_station';
}
