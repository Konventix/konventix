import { trans } from 'laravel-vue-i18n';

type SeatRowState = Konventix.Resources.Enums.SeatRowState;

/**
 * The words for a row's state in the editor (ADR-0090, design §4.4): the
 * outline on the plan, the inspector and the tree say the same thing, so one
 * function. A lookup at call time, never a module constant — the words are
 * catalog entries (ADR-0068). `empty` is the absence of a state and says
 * nothing on the plan (`null`).
 */
export function rowStateLabel(state: SeatRowState): string | null {
    switch (state) {
        case 'held':
            return trans('Held');
        case 'booked':
            return trans('Booked');
        default:
            return null;
    }
}

/** The text tags written after a row's label on the plan and in the tree, in order. */
export function rowTags(
    groupsOnly: boolean,
    state: SeatRowState | null,
): string[] {
    const tags: string[] = [];

    if (groupsOnly) {
        tags.push(trans('Groups only'));
    }

    const stateText = state === null ? null : rowStateLabel(state);

    if (stateText !== null) {
        tags.push(stateText);
    }

    return tags;
}
