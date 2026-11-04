import { trans } from 'laravel-vue-i18n';

type Checkpoint = Konventix.Admission.Data.CheckpointOptionData;
type Lane = Konventix.Admission.Data.LaneOptionData;

/**
 * Lane and placement logic of the Devices and Label stations tabs (#655,
 * D-BDG-13), kept out of the pages so vitest can prove it.
 */

/** A Select item cannot carry '' or null, so "no lane" and "whole event" are sentinels. */
export const NO_LANE = '__none__';
export const WHOLE_EVENT = '__event__';

export type PlacementOption = { value: string; label: string };

/** The lanes of one checkpoint, in the order the server sent them. */
export function lanesOf(lanes: Lane[], checkpointId: string | null): Lane[] {
    return checkpointId === null
        ? []
        : lanes.filter((lane) => lane.checkpointId === checkpointId);
}

/** What a station can be assigned to: the event, each door, each lane of a door. */
export function placementOptions(
    checkpoints: Checkpoint[],
    lanes: Lane[],
): PlacementOption[] {
    return [
        { value: WHOLE_EVENT, label: trans('Whole event') },
        ...checkpoints.flatMap((checkpoint) => [
            {
                value: `checkpoint:${checkpoint.id}`,
                label: trans(':checkpoint (all lanes)', {
                    checkpoint: checkpoint.name,
                }),
            },
            ...lanesOf(lanes, checkpoint.id).map((lane) => ({
                value: `lane:${lane.id}`,
                label: trans(':checkpoint → :lane', {
                    checkpoint: checkpoint.name,
                    lane: lane.name,
                }),
            })),
        ]),
    ];
}

/** The option value that stands for a station's current assignment. */
export function placementValue(station: {
    checkpointId: string | null;
    laneId: string | null;
}): string {
    if (station.laneId !== null) {
        return `lane:${station.laneId}`;
    }

    return station.checkpointId === null
        ? WHOLE_EVENT
        : `checkpoint:${station.checkpointId}`;
}

/** The request body for an option value; a lane implies its checkpoint server-side. */
export function placementPayload(value: string): {
    checkpointId: string | null;
    laneId: string | null;
} {
    if (value.startsWith('lane:')) {
        return { checkpointId: null, laneId: value.slice('lane:'.length) };
    }

    if (value.startsWith('checkpoint:')) {
        return {
            checkpointId: value.slice('checkpoint:'.length),
            laneId: null,
        };
    }

    return { checkpointId: null, laneId: null };
}

/** The same, for the plain select of a lane: the sentinel means none. */
export function lanePayload(value: string): string | null {
    return value === NO_LANE ? null : value;
}
