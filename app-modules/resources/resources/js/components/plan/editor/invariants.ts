import { trans } from 'laravel-vue-i18n';
import { elementKindLabel } from '../labels';
import type { PlanDocument, PlanElement } from './document';
import { ALLOWED_PARENTS } from './document';

type CapacityMode = Konventix.Resources.Enums.CapacityMode;

/**
 * The client mirror of `PlanInvariants::check()` (design §6.1 step 2).
 * Same rules, same keys (`document.elements.<index>.<field>`) as the
 * server's 422, so the validation panel lists both sources alike and the
 * Save button can stay disabled for what the server would refuse anyway.
 *
 * The unit-mode check (item 6 of the 2026-09-10 fix wave, #278) mirrors the
 * server's: `categories` carries every category's capacity mode, not only
 * its id, so a quantity-mode category placed on the plan is refused here
 * too, not only after a round trip to the server.
 *
 * Rows (ADR-0090, design §4.3) are checked the same way, with the same catalog
 * keys: a `seatRowId` names a row of the document and sits on a place only,
 * a row has a label unique in the plan ignoring case, and at least two
 * places. A row's issues are keyed `document.seatRows.<index>.<field>` and
 * carry the row's id as `elementId`, which the panel hands to "select".
 */
export type InvariantIssue = {
    index: number;
    elementId: string;
    field: string;
    key: string;
    message: string;
};

type Indexed = { element: PlanElement; index: number };

function hasCycle(byId: Map<string, Indexed>, element: PlanElement): boolean {
    const seen = new Set<string>([element.id]);
    let current = element.parentId;

    while (current !== null) {
        if (seen.has(current)) {
            return true;
        }

        seen.add(current);
        current = byId.get(current)?.element.parentId ?? null;
    }

    return false;
}

const ROW_MIN_PLACES = 2;

export function checkInvariants(
    document: PlanDocument,
    categories: Readonly<Record<string, CapacityMode>>,
): InvariantIssue[] {
    const issues: InvariantIssue[] = [];
    const byId = new Map<string, Indexed>();
    const refs = new Set<string>();

    const report = (
        index: number,
        element: PlanElement,
        field: string,
        message: string,
    ): void => {
        issues.push({
            index,
            elementId: element.id,
            field,
            key: `document.elements.${index}.${field}`,
            message,
        });
    };

    document.elements.forEach((element, index) => {
        if (byId.has(element.id)) {
            report(
                index,
                element,
                'id',
                trans('Id :id is used twice.', { id: element.id }),
            );
        } else {
            byId.set(element.id, { element, index });
        }
    });

    const rowIds = new Set<string>();

    document.seatRows.forEach((row, index) => {
        if (rowIds.has(row.id)) {
            issues.push({
                index,
                elementId: row.id,
                field: 'id',
                key: `document.seatRows.${index}.id`,
                message: trans('Row id is used more than once.'),
            });

            return;
        }

        rowIds.add(row.id);
    });

    const rowPlaces = new Map<string, number>();

    document.elements.forEach((element, index) => {
        if (element.seatRowId !== null) {
            if (element.kind !== 'place') {
                report(
                    index,
                    element,
                    'seatRowId',
                    trans('Only a place can be in a row.'),
                );
            } else if (!rowIds.has(element.seatRowId)) {
                report(
                    index,
                    element,
                    'seatRowId',
                    trans('The row does not exist.'),
                );
            } else {
                rowPlaces.set(
                    element.seatRowId,
                    (rowPlaces.get(element.seatRowId) ?? 0) + 1,
                );
            }
        }

        if (element.parentId !== null) {
            const parent = byId.get(element.parentId);

            if (!parent) {
                report(
                    index,
                    element,
                    'parentId',
                    trans('The parent does not exist.'),
                );
            } else if (
                !ALLOWED_PARENTS[element.kind].includes(parent.element.kind)
            ) {
                report(
                    index,
                    element,
                    'parentId',
                    trans('A :kind cannot sit inside a :parent.', {
                        // Lower-cased for the English sentence; a catalog
                        // that capitalises nouns writes `:Kind`/`:Parent`.
                        kind: elementKindLabel(element.kind).toLowerCase(),
                        parent: elementKindLabel(
                            parent.element.kind,
                        ).toLowerCase(),
                    }),
                );
            } else if (hasCycle(byId, element)) {
                report(
                    index,
                    element,
                    'parentId',
                    trans('The parent chain loops back to this element.'),
                );
            }
        }

        if (element.ref !== null && element.ref !== '') {
            if (refs.has(element.ref)) {
                report(
                    index,
                    element,
                    'ref',
                    trans('Ref :ref is used twice.', { ref: element.ref }),
                );
            } else {
                refs.add(element.ref);
            }
        }

        if (element.kind === 'place') {
            if (!element.resourceTypeId) {
                report(
                    index,
                    element,
                    'resourceTypeId',
                    trans('A place needs a category.'),
                );
            } else if (!(element.resourceTypeId in categories)) {
                report(
                    index,
                    element,
                    'resourceTypeId',
                    trans('The category does not belong to this event.'),
                );
            } else if (categories[element.resourceTypeId] !== 'unit') {
                report(
                    index,
                    element,
                    'resourceTypeId',
                    trans('The category must be in unit mode to hold a place.'),
                );
            }
        }

        if (element.kind === 'station') {
            if ((element.label ?? '').trim() === '') {
                report(
                    index,
                    element,
                    'label',
                    trans('A station needs a name.'),
                );
            }

            if (element.stationType === null) {
                report(
                    index,
                    element,
                    'stationType',
                    trans('A station needs a type.'),
                );
            }

            if (element.shape.type !== 'point') {
                report(
                    index,
                    element,
                    'shape.type',
                    trans('A station is a single point.'),
                );
            }
        }

        if (
            element.shape.type === 'polygon' &&
            (element.shape.points?.length ?? 0) < 3
        ) {
            report(
                index,
                element,
                'shape.points',
                trans('A polygon needs at least three points.'),
            );
        }
    });

    const labels = new Set<string>();

    document.seatRows.forEach((row, index) => {
        const report = (field: string, message: string): void => {
            issues.push({
                index,
                elementId: row.id,
                field,
                key: `document.seatRows.${index}.${field}`,
                message,
            });
        };
        const label = row.label.trim().toLowerCase();

        if (label === '') {
            report('label', trans('A row needs a label.'));
        } else if (labels.has(label)) {
            report('label', trans('Row label is used more than once.'));
        }

        labels.add(label);

        if ((rowPlaces.get(row.id) ?? 0) < ROW_MIN_PLACES) {
            report('places', trans('A row needs at least two places.'));
        }
    });

    return issues;
}
