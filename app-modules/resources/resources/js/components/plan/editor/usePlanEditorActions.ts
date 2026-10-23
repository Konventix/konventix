import type { Bbox } from '../geometry';
import { stationTypeLabel } from '../stationLabels';
import { elementById } from './document';
import type { Point } from './document';
import type { GroupSpec } from './planEditing';
import {
    annotationAt,
    buildGroup,
    placeAt,
    regeneratedChildren,
    stationAt,
} from './planEditing';
import {
    assignToRow,
    dissolveRow,
    formRow,
    nextRowLabel,
    placesOf,
} from './rowEditing';
import { newUlid } from './ulid';
import type { PlanStore } from './usePlanStore';

/**
 * The page-level actions that turn a canvas click or a dialog submit into
 * document mutations: where a new place or annotation lands (the single
 * selected container, else the root; a station always at the root), creating a group, regenerating one,
 * the row actions (form, dissolve, assign — ADR-0090), and the two
 * housekeeping actions the shortcuts and the validation panel call into
 * (delete the selection, select-and-reveal an id or a row). Split out of
 * `Edit.vue` to keep the page itself under the house's ~300-line ceiling —
 * the same reason `SeatPlanScene.vue` grew `geometry.ts` and
 * `useScenePointer.ts` beside it instead of carrying their logic inline.
 */
export function usePlanEditorActions(
    store: PlanStore,
    categories: Konventix.Resources.Data.CategoryData[],
    onGroupCreated: (bbox: Bbox) => void,
) {
    /** The parent a new element gets: the single selected container, else the root. */
    function targetParent(): string | null {
        const single =
            store.selectedElements.value.length === 1
                ? store.selectedElements.value[0]
                : null;

        if (single && (single.kind === 'group' || single.kind === 'zone')) {
            return single.id;
        }

        if (single?.parentId) {
            return single.parentId;
        }

        return null;
    }

    function createAt(point: Point): void {
        const parentId = targetParent();

        if (store.tool.value === 'annotation') {
            const annotation = annotationAt(
                store.document.value,
                point,
                parentId,
                newUlid,
            );
            store.addElements('add-annotation', [annotation]);
            store.select([annotation.id]);

            return;
        }

        if (store.tool.value === 'station') {
            const station = stationAt(
                point,
                store.stationType.value,
                stationTypeLabel(store.stationType.value),
                newUlid,
            );
            store.addElements('add-station', [station]);
            store.select([station.id]);

            return;
        }

        const category = categories[0];

        if (!category) {
            return;
        }

        const place = placeAt(
            store.document.value,
            point,
            parentId,
            category.id,
            newUlid,
        );
        store.addElements('add-place', [place]);
        store.select([place.id]);
    }

    function createGroup(spec: GroupSpec): void {
        const { elements, bbox } = buildGroup(
            store.document.value,
            spec,
            newUlid,
        );
        store.addElements('add-group', elements);
        store.select([elements[0].id]);
        store.tool.value = 'select';
        onGroupCreated(bbox);
    }

    function regenerate(groupId: string): void {
        const children = regeneratedChildren(
            store.document.value,
            groupId,
            newUlid,
        );

        if (!children) {
            return;
        }

        store.applyMutation(
            'regenerate',
            (draft) => {
                draft.elements = [
                    ...draft.elements.filter(
                        (element) => element.parentId !== groupId,
                    ),
                    ...children,
                ];
            },
            false,
        );
        store.select([groupId]);
    }

    function deleteSelection(): void {
        if (store.selection.value.length > 0) {
            store.removeElements(store.selection.value);
        }
    }

    /**
     * "Form row" (ADR-0090, D-RES-09): the selected places become a new row
     * with the next free label; any of them already in a row leave it. A row
     * is two places or more, so one place (or none) does nothing.
     */
    function formRowFromSelection(): void {
        const places = placesOf(store.selectedElements.value);

        if (places.length < 2) {
            return;
        }

        store.applyMutation(
            'form-row',
            (draft) =>
                formRow(
                    draft,
                    places.map((place) => place.id),
                    newUlid(),
                    nextRowLabel(store.document.value),
                ),
            false,
        );
    }

    /** "Dissolve row": the rows the selected places are in are gone, their places stay. */
    function dissolveSelectedRows(): void {
        const rowIds = new Set(
            placesOf(store.selectedElements.value)
                .map((place) => place.seatRowId)
                .filter((id): id is string => id !== null),
        );

        if (rowIds.size === 0) {
            return;
        }

        store.applyMutation(
            'dissolve-row',
            (draft) => {
                for (const rowId of rowIds) {
                    dissolveRow(draft, rowId);
                }
            },
            false,
        );
    }

    function dissolveRowById(rowId: string): void {
        store.applyMutation(
            'dissolve-row',
            (draft) => dissolveRow(draft, rowId),
            false,
        );
    }

    /** The selected places go into `rowId`, or out of every row (`null`). */
    function assignSelectionToRow(rowId: string | null): void {
        const places = placesOf(store.selectedElements.value);

        if (places.length === 0) {
            return;
        }

        store.applyMutation(
            'assign-row',
            (draft) =>
                assignToRow(
                    draft,
                    places.map((place) => place.id),
                    rowId,
                ),
            false,
        );
    }

    /** An element, or — for a row's id, as the validation panel sends it — the row's places. */
    function selectAndReveal(id: string): void {
        if (elementById(store.document.value, id)) {
            store.select([id]);

            return;
        }

        if (store.document.value.seatRows.some((row) => row.id === id)) {
            store.selectRow(id);
        }
    }

    return {
        createAt,
        createGroup,
        regenerate,
        deleteSelection,
        selectAndReveal,
        formRowFromSelection,
        dissolveSelectedRows,
        dissolveRowById,
        assignSelectionToRow,
    };
}
