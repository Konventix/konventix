/**
 * A small hall for the orientation tests: one zone, a row of two places in
 * it, a stage fixture and a free-text note, on a 12 m x 6 m page. Absolute
 * positions (parents compose by translation, no rotations):
 *
 *   zone  (1000, 500)  9000 x 5000      -> content box, centre (5500, 3000)
 *   row   (1500, 1000) 3000 x 1000
 *   A-1   (1700, 1200) 800 x 800        -> centre (2100, 1600)
 *   A-2   (2700, 1200) 800 x 800        -> centre (3100, 1600)
 *   stage (4500, 1000) 3000 x 800
 *   note  (8000, 4000) "Exit", 300 mm
 */
type Plan = Konventix.Resources.Data.PlanViewData;
type Element = Konventix.Resources.Data.PlanElementData;
type Category = Konventix.Resources.Data.CategoryData;

export function element(
    overrides: Partial<Element> & Pick<Element, 'id' | 'kind'>,
): Element {
    return {
        parentId: null,
        ref: null,
        label: null,
        layer: 'default',
        x: 0,
        y: 0,
        rotation: 0,
        shape: {
            type: 'rect',
            w: 800,
            h: 800,
            radius: null,
            rx: null,
            ry: null,
            points: null,
        },
        locked: false,
        originId: null,
        token: null,
        layout: null,
        labelSchema: null,
        resourceTypeId: null,
        accessible: false,
        detached: false,
        blocked: false,
        seatRowId: null,
        fixtureType: null,
        text: null,
        fontSizeMm: null,
        stationType: null,
        active: null,
        ...overrides,
    };
}

function rect(w: number, h: number): Element['shape'] {
    return {
        type: 'rect',
        w,
        h,
        radius: null,
        rx: null,
        ry: null,
        points: null,
    };
}

export const category: Category = {
    id: 'cat-1',
    name: 'Standard',
    token: 'chart-1',
    symbol: 'armchair',
    description: null,
    mode: 'unit',
};

export const hall: Plan = {
    id: 'plan-1',
    name: 'Hall',
    floorLabel: null,
    widthMm: 12000,
    heightMm: 6000,
    background: null,
    document: {
        schema: 'konventix.plan/v1',
        seatRows: [],
        elements: [
            element({
                id: 'zone',
                kind: 'zone',
                label: 'Hall',
                x: 1000,
                y: 500,
                shape: rect(9000, 5000),
            }),
            element({
                id: 'row',
                kind: 'group',
                parentId: 'zone',
                label: 'Row A',
                x: 500,
                y: 500,
                shape: rect(3000, 1000),
            }),
            element({
                id: 'a1',
                kind: 'place',
                parentId: 'row',
                ref: 'A-1',
                x: 200,
                y: 200,
                resourceTypeId: 'cat-1',
            }),
            element({
                id: 'a2',
                kind: 'place',
                parentId: 'row',
                ref: 'A-2',
                x: 1200,
                y: 200,
                resourceTypeId: 'cat-1',
            }),
            element({
                id: 'stage',
                kind: 'fixture',
                fixtureType: 'stage',
                label: 'Stage',
                x: 4500,
                y: 1000,
                shape: rect(3000, 800),
            }),
            element({
                id: 'note',
                kind: 'annotation',
                text: 'Exit',
                fontSizeMm: 300,
                x: 8000,
                y: 4000,
                shape: {
                    type: 'point',
                    w: null,
                    h: null,
                    radius: null,
                    rx: null,
                    ry: null,
                    points: null,
                },
            }),
        ],
    },
};
