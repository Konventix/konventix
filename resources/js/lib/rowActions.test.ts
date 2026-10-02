import { describe, expect, it, vi } from 'vitest';
import type { RowAction } from './rowActions';
import { runRowAction, splitRowActions } from './rowActions';

const a = (label: string, extra: Partial<RowAction> = {}): RowAction =>
    ({ label, onSelect: vi.fn(), ...extra }) as RowAction;

describe('splitRowActions', () => {
    it('shows at most two promoted actions, the rest go to the menu', () => {
        const actions = [
            a('A', { inline: true }),
            a('B', { inline: true }),
            a('C', { inline: true }),
            a('D'),
        ];
        const { inline, menu } = splitRowActions(actions);
        expect(inline.map((x) => x.label)).toEqual(['A', 'B']);
        expect(menu.map((x) => x.label)).toEqual(['C', 'D']);
    });

    it('never promotes a destructive action', () => {
        const del = {
            label: 'Delete',
            onSelect: vi.fn(),
            destructive: true,
            inline: true,
            confirm: { title: 't', confirmLabel: 'Delete' },
        } as unknown as RowAction;
        expect(splitRowActions([del]).inline).toEqual([]);
        expect(splitRowActions([del]).menu).toEqual([del]);
    });

    it('puts destructive actions last in the menu', () => {
        const del = {
            label: 'Delete',
            onSelect: vi.fn(),
            destructive: true,
            confirm: { title: 't', confirmLabel: 'Delete' },
        } as RowAction;
        expect(
            splitRowActions([del, a('Duplicate')]).menu.map((x) => x.label),
        ).toEqual(['Duplicate', 'Delete']);
    });
});

describe('runRowAction', () => {
    it('runs a destructive action only after confirmation', async () => {
        const onSelect = vi.fn();
        const del = {
            label: 'Delete',
            onSelect,
            destructive: true,
            confirm: { title: 't', confirmLabel: 'Delete' },
        } as RowAction;
        await runRowAction(del, async () => false);
        expect(onSelect).not.toHaveBeenCalled();
        await runRowAction(del, async () => true);
        expect(onSelect).toHaveBeenCalledTimes(1);
    });

    it('forwards the return-focus target to the confirmation', async () => {
        const del = {
            label: 'Delete',
            onSelect: vi.fn(),
            destructive: true,
            confirm: { title: 't', confirmLabel: 'Delete' },
        } as RowAction;
        const ask = vi.fn(async () => true);
        const target = { focus: vi.fn() } as unknown as HTMLElement;
        await runRowAction(del, ask, target);
        expect(ask).toHaveBeenCalledWith(
            { title: 't', confirmLabel: 'Delete', destructive: true },
            target,
        );
    });

    it('forwards the confirmation cancel label to ask()', async () => {
        const del = {
            label: 'Finish',
            onSelect: vi.fn(),
            destructive: true,
            confirm: {
                title: 't',
                confirmLabel: 'Finish',
                cancelLabel: 'Keep it running',
            },
        } as RowAction;
        const ask = vi.fn(async () => true);
        await runRowAction(del, ask);
        expect(ask).toHaveBeenCalledWith(
            {
                title: 't',
                confirmLabel: 'Finish',
                cancelLabel: 'Keep it running',
                destructive: true,
            },
            undefined,
        );
    });

    it('runs a plain action without asking', async () => {
        const ask = vi.fn();
        const action = a('Duplicate');
        await runRowAction(action, ask);
        expect(ask).not.toHaveBeenCalled();
        expect(
            (action as { onSelect: () => void }).onSelect,
        ).toHaveBeenCalledTimes(1);
    });
});
