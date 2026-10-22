import { describe, expect, it } from 'vitest';
import type { DraftElement, PlanDocument } from './document';
import { newElement } from './document';
import { checkInvariants } from './invariants';

/**
 * The client mirror of `PlanInvariants::check()` (design §6.1 step 2): the
 * same seven rules, keyed exactly like the server's 422 so the validation
 * panel can show both in one list.
 */
const CATEGORY = '01HZZZZZZZZZZZZZZZZZZZZZZ1';
const CATEGORIES = { [CATEGORY]: 'unit' as const };

function documentOf(...elements: DraftElement[]): PlanDocument {
    return {
        schema: 'konventix.plan/v1',
        elements,
        seatRows: [],
    } as PlanDocument;
}

function place(
    id: string,
    overrides: Partial<DraftElement> = {},
): DraftElement {
    return newElement('place', id, {
        resourceTypeId: CATEGORY,
        ref: id,
        ...overrides,
    });
}

describe('checkInvariants', () => {
    it('accepts a well-formed document', () => {
        const group = newElement('group', 'g1', { label: 'A' });

        expect(
            checkInvariants(
                documentOf(group, place('p1', { parentId: 'g1' })),
                CATEGORIES,
            ),
        ).toEqual([]);
    });

    it('reports a duplicate id on the second occurrence', () => {
        const issues = checkInvariants(
            documentOf(place('p1'), place('p1', { ref: 'x' })),
            CATEGORIES,
        );

        expect(issues).toHaveLength(1);
        expect(issues[0]).toMatchObject({
            index: 1,
            field: 'id',
            key: 'document.elements.1.id',
        });
    });

    it('reports a missing parent', () => {
        const issues = checkInvariants(
            documentOf(place('p1', { parentId: 'nope' })),
            CATEGORIES,
        );

        expect(issues[0]).toMatchObject({
            field: 'parentId',
            key: 'document.elements.0.parentId',
        });
    });

    it('reports a forbidden parent kind', () => {
        const issues = checkInvariants(
            documentOf(
                place('p1'),
                newElement('zone', 'z1', { parentId: 'p1' }),
            ),
            CATEGORIES,
        );

        expect(issues[0]).toMatchObject({ index: 1, field: 'parentId' });
    });

    it('reports a cycle without looping forever', () => {
        const a = newElement('group', 'a', { parentId: 'b' });
        const b = newElement('group', 'b', { parentId: 'a' });

        const issues = checkInvariants(documentOf(a, b), CATEGORIES);

        expect(issues.map((issue) => issue.field)).toEqual([
            'parentId',
            'parentId',
        ]);
    });

    it('reports a duplicate ref on the second occurrence', () => {
        const issues = checkInvariants(
            documentOf(
                place('p1', { ref: 'A-01' }),
                place('p2', { ref: 'A-01' }),
            ),
            CATEGORIES,
        );

        expect(issues).toEqual([
            expect.objectContaining({
                index: 1,
                field: 'ref',
                key: 'document.elements.1.ref',
            }),
        ]);
    });

    it('reports a place without a category and one with a foreign category', () => {
        const issues = checkInvariants(
            documentOf(
                place('p1', { resourceTypeId: null }),
                place('p2', { resourceTypeId: 'other' }),
            ),
            CATEGORIES,
        );

        expect(issues.map((issue) => issue.key)).toEqual([
            'document.elements.0.resourceTypeId',
            'document.elements.1.resourceTypeId',
        ]);
    });

    it('reports a place whose category is not unit mode', () => {
        const issues = checkInvariants(documentOf(place('p1')), {
            [CATEGORY]: 'quantity',
        });

        expect(issues).toEqual([
            expect.objectContaining({
                field: 'resourceTypeId',
                key: 'document.elements.0.resourceTypeId',
            }),
        ]);
    });

    it('reports a polygon with fewer than three points', () => {
        const fixture = newElement('fixture', 'f1', {
            shape: {
                type: 'polygon',
                w: null,
                h: null,
                radius: null,
                rx: null,
                ry: null,
                points: [
                    [0, 0],
                    [10, 0],
                ],
            },
        });

        expect(
            checkInvariants(documentOf(fixture), CATEGORIES)[0],
        ).toMatchObject({
            field: 'shape.points',
            key: 'document.elements.0.shape.points',
        });
    });
    describe('stations (ADR-0086)', () => {
        it('accepts a station at the root and in a zone', () => {
            const zone = newElement('zone', 'z1');

            expect(
                checkInvariants(
                    documentOf(
                        zone,
                        newElement('station', 's1', { label: 'Desk' }),
                        newElement('station', 's2', {
                            label: 'Pickup',
                            stationType: 'pickup',
                            parentId: 'z1',
                        }),
                    ),
                    CATEGORIES,
                ),
            ).toEqual([]);
        });

        it('reports a station without a name, without a type and with a shape that is not a point', () => {
            const issues = checkInvariants(
                documentOf(
                    newElement('station', 's1', { label: '  ' }),
                    newElement('station', 's2', {
                        label: 'Desk',
                        stationType: null,
                    }),
                    newElement('station', 's3', {
                        label: 'Box',
                        shape: {
                            type: 'rect',
                            w: 800,
                            h: 800,
                            radius: null,
                            rx: null,
                            ry: null,
                            points: null,
                        },
                    }),
                ),
                CATEGORIES,
            );

            expect(issues.map((issue) => issue.key)).toEqual([
                'document.elements.0.label',
                'document.elements.1.stationType',
                'document.elements.2.shape.type',
            ]);
        });

        it('refuses a station inside a group and allows an annotation inside a station', () => {
            const issues = checkInvariants(
                documentOf(
                    newElement('group', 'g1', { label: 'A' }),
                    newElement('station', 's1', {
                        label: 'Desk',
                        parentId: 'g1',
                    }),
                    newElement('annotation', 'a1', { parentId: 's1' }),
                ),
                CATEGORIES,
            );

            expect(issues).toHaveLength(1);
            expect(issues[0]).toMatchObject({
                key: 'document.elements.1.parentId',
            });
        });
    });

    /**
     * Rows (ADR-0090, design §4.3): the same rules, keys and order as
     * `SeatRowProjectionTest.php`, so the panel lists what the server would
     * refuse before the save is tried.
     */
    describe('rows', () => {
        function rowDocument(
            elements: DraftElement[],
            seatRows: PlanDocument['seatRows'],
        ): PlanDocument {
            return {
                schema: 'konventix.plan/v1',
                elements,
                seatRows,
            } as PlanDocument;
        }

        const row = (id: string, label: string) => ({
            id,
            label,
            groupsOnly: false,
        });

        it('accepts a row of two places', () => {
            expect(
                checkInvariants(
                    rowDocument(
                        [
                            place('p1', { seatRowId: 'r1' }),
                            place('p2', { seatRowId: 'r1' }),
                            place('p3'),
                        ],
                        [row('r1', 'Row 1')],
                    ),
                    CATEGORIES,
                ),
            ).toEqual([]);
        });

        it('refuses a place that names a row the document does not have', () => {
            const issues = checkInvariants(
                rowDocument([place('p1', { seatRowId: 'ghost' })], []),
                CATEGORIES,
            );

            expect(issues).toEqual([
                expect.objectContaining({
                    field: 'seatRowId',
                    key: 'document.elements.0.seatRowId',
                    elementId: 'p1',
                }),
            ]);
        });

        it('refuses a row id on anything but a place', () => {
            const issues = checkInvariants(
                rowDocument(
                    [
                        newElement('zone', 'z1', { seatRowId: 'r1' }),
                        place('p1', { seatRowId: 'r1' }),
                        place('p2', { seatRowId: 'r1' }),
                    ],
                    [row('r1', 'Row 1')],
                ),
                CATEGORIES,
            );

            expect(issues.map((issue) => issue.key)).toEqual([
                'document.elements.0.seatRowId',
            ]);
        });

        it('refuses a row with fewer than two places, keyed on the row and carrying its id', () => {
            const issues = checkInvariants(
                rowDocument(
                    [place('p1', { seatRowId: 'r1' })],
                    [row('r1', 'Row 1'), row('r2', 'Row 2')],
                ),
                CATEGORIES,
            );

            expect(issues).toEqual([
                expect.objectContaining({
                    index: 0,
                    elementId: 'r1',
                    key: 'document.seatRows.0.places',
                }),
                expect.objectContaining({
                    index: 1,
                    elementId: 'r2',
                    key: 'document.seatRows.1.places',
                }),
            ]);
        });

        it('refuses a repeated label ignoring case and space, and a blank one', () => {
            const issues = checkInvariants(
                rowDocument(
                    [
                        place('p1', { seatRowId: 'r1' }),
                        place('p2', { seatRowId: 'r1' }),
                        place('p3', { seatRowId: 'r2' }),
                        place('p4', { seatRowId: 'r2' }),
                        place('p5', { seatRowId: 'r3' }),
                        place('p6', { seatRowId: 'r3' }),
                    ],
                    [
                        row('r1', 'Row 1'),
                        row('r2', '  ROW 1 '),
                        row('r3', '  '),
                    ],
                ),
                CATEGORIES,
            );

            expect(issues.map((issue) => issue.key)).toEqual([
                'document.seatRows.1.label',
                'document.seatRows.2.label',
            ]);
        });

        it('refuses a repeated row id on its second occurrence', () => {
            const issues = checkInvariants(
                rowDocument(
                    [
                        place('p1', { seatRowId: 'r1' }),
                        place('p2', { seatRowId: 'r1' }),
                    ],
                    [row('r1', 'Row 1'), row('r1', 'Other')],
                ),
                CATEGORIES,
            );

            expect(issues.map((issue) => issue.key)).toEqual([
                'document.seatRows.1.id',
            ]);
        });
    });
});
