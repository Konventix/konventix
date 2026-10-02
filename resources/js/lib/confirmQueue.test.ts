import { describe, expect, it, vi } from 'vitest';
import { createConfirmQueue } from './confirmQueue';

const options = { title: 'Delete SX31?', confirmLabel: 'Delete', destructive: true };

describe('createConfirmQueue', () => {
    it('resolves true on confirm and clears the dialog', async () => {
        const queue = createConfirmQueue();
        const answer = queue.ask(options);
        expect(queue.current.value).toEqual(options);
        queue.settle(true);
        await expect(answer).resolves.toBe(true);
        expect(queue.current.value).toBeNull();
    });

    it('resolves false on cancel or Esc', async () => {
        const queue = createConfirmQueue();
        const answer = queue.ask(options);
        queue.settle(false);
        await expect(answer).resolves.toBe(false);
    });

    it('settles only once even if confirmed twice', async () => {
        const queue = createConfirmQueue();
        const answer = queue.ask(options);
        queue.settle(true);
        queue.settle(true);
        await expect(answer).resolves.toBe(true);
        expect(queue.current.value).toBeNull();
    });

    it('cancels a pending question when a new one is asked', async () => {
        const queue = createConfirmQueue();
        const first = queue.ask(options);
        const second = queue.ask({ ...options, title: 'Second' });
        await expect(first).resolves.toBe(false);
        queue.settle(true);
        await expect(second).resolves.toBe(true);
    });

    it('refocuses the element that was focused when asked, once, if still connected', async () => {
        const trigger = { isConnected: true, focus: vi.fn() };
        const queue = createConfirmQueue(() => trigger);
        const answer = queue.ask(options);
        queue.settle(false);
        queue.settle(false);
        await answer;
        expect(trigger.focus).toHaveBeenCalledTimes(1);
    });

    it('does not refocus an element that left the document', async () => {
        const trigger = { isConnected: false, focus: vi.fn() };
        const queue = createConfirmQueue(() => trigger);
        const answer = queue.ask(options);
        queue.settle(true);
        await answer;
        expect(trigger.focus).not.toHaveBeenCalled();
    });
});
