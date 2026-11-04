import { describe, expect, it, vi } from 'vitest';
import { attendeeColumns } from './columns';
import type { AttendeeListRow } from './columns';

/**
 * F3c (D-RES-04): the door's check-in page can show where a guest sits, so
 * its list offers "Show seat on the plan" in the row menu — and the attendee
 * list, which has no panel to show it in, does not.
 */
vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));
vi.mock('@/routes/admin/registrations', () => ({
    show: (id: string) => ({ url: `/registrations/${id}` }),
}));
vi.mock('@/routes/admin/tickets', () => ({
    show: (id: string) => ({ url: `/tickets/${id}` }),
}));
vi.mock('@/routes/admin/users', () => ({
    edit: (id: string) => ({ url: `/users/${id}` }),
}));

type Action = { label: string; inline?: boolean; onSelect?: () => void };

const row = {
    admissionId: 't1',
    name: 'Anna Beispiel',
    canCheckIn: true,
    canCheckOut: false,
    buyerUserId: null,
} as unknown as AttendeeListRow;

/** The row menu of the last column, as the data table would build it. */
function menuOf(columns: ReturnType<typeof attendeeColumns>): Action[] {
    const actions = columns.at(-1) as unknown as {
        cell: (context: { row: { original: AttendeeListRow } }) => {
            props: { actions: Action[] };
        };
    };

    return actions.cell({ row: { original: row } }).props.actions;
}

describe('attendeeColumns row menu', () => {
    it('offers nothing about seats unless the page can show them', () => {
        const labels = menuOf(
            attendeeColumns({ onCheckIn: vi.fn(), onCheckOut: vi.fn() }),
        ).map((action) => action.label);

        expect(labels).toEqual(['Check in', 'Show ticket']);
    });

    it('offers "Show seat on the plan" in the menu, not inline, and selects the row', () => {
        const onShowSeat = vi.fn();
        const actions = menuOf(
            attendeeColumns({
                onCheckIn: vi.fn(),
                onCheckOut: vi.fn(),
                onShowSeat,
            }),
        );
        const show = actions.find(
            (action) => action.label === 'Show seat on the plan',
        );

        expect(show).toBeDefined();
        expect(show?.inline).toBeUndefined();

        show?.onSelect?.();

        expect(onShowSeat).toHaveBeenCalledWith(row);
    });

    it('offers "Reprint label" only when the page can print, and only for a valid ticket', () => {
        const onReprintLabel = vi.fn();
        const labelsOf = (state: string) => {
            const withState = { ...row, state } as unknown as AttendeeListRow;
            const actions = attendeeColumns({
                onCheckIn: vi.fn(),
                onCheckOut: vi.fn(),
                onReprintLabel,
            }).at(-1) as unknown as {
                cell: (context: { row: { original: AttendeeListRow } }) => {
                    props: { actions: Action[] };
                };
            };

            return actions
                .cell({ row: { original: withState } })
                .props.actions.map((action) => action.label);
        };

        expect(
            menuOf(
                attendeeColumns({ onCheckIn: vi.fn(), onCheckOut: vi.fn() }),
            ).map((a) => a.label),
        ).not.toContain('Reprint label');
        expect(labelsOf('assigned')).toContain('Reprint label');
        expect(labelsOf('issued')).toContain('Reprint label');
        expect(labelsOf('revoked')).not.toContain('Reprint label');
        expect(labelsOf('expired')).not.toContain('Reprint label');
    });

    it('selects the row for the reprint dialog', () => {
        const onReprintLabel = vi.fn();
        // The shared row has no state, so give the menu one that qualifies.
        const withState = {
            ...row,
            state: 'assigned',
        } as unknown as AttendeeListRow;
        const column = attendeeColumns({
            onCheckIn: vi.fn(),
            onCheckOut: vi.fn(),
            onReprintLabel,
        }).at(-1) as unknown as {
            cell: (context: { row: { original: AttendeeListRow } }) => {
                props: { actions: Action[] };
            };
        };
        const reprint = column
            .cell({ row: { original: withState } })
            .props.actions.find((action) => action.label === 'Reprint label');

        reprint?.onSelect?.();

        expect(onReprintLabel).toHaveBeenCalledWith(withState);
    });
});
