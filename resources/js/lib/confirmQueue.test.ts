import { describe, expect, it, vi } from 'vitest';
import { createConfirmQueue } from './confirmQueue';

const options = {
    title: 'Delete SX31?',
    confirmLabel: 'Delete',
    destructive: true,
};

describe('createConfirmQueue', () => {
    it('resolves true on confirm and clears the dialog', async () => {
        const queue = createConfirmQueue();
        const answer = queue.ask(options);
        expect(queue.current.value).toEqual(options);
        queue.settle(true);
        await expect(answer).resolves.toBe(true);
        expect(queue.current.value).toBeNull();
    });

    it('passes a cancel label through to the dialog', () => {
        const queue = createConfirmQueue();
        const withCancel = { ...options, cancelLabel: 'Keep it running' };
        void queue.ask(withCancel);
        expect(queue.current.value).toEqual(withCancel);
        expect(queue.current.value?.cancelLabel).toBe('Keep it running');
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

    it('resolves true when reka closes the dialog right after the confirm (settle(false) after settle(true))', async () => {
        const queue = createConfirmQueue(() => null);
        const answer = queue.ask(options);
        queue.settle(true);
        queue.settle(false);
        await expect(answer).resolves.toBe(true);
    });

    it('settle does not move focus', async () => {
        const trigger = { isConnected: true, focus: vi.fn() };
        const queue = createConfirmQueue(() => trigger);
        const answer = queue.ask(options);
        queue.settle(false);
        await answer;
        expect(trigger.focus).not.toHaveBeenCalled();
    });

    it('restoreFocus focuses a connected target once', () => {
        const trigger = { isConnected: true, focus: vi.fn() };
        const queue = createConfirmQueue(() => trigger);
        void queue.ask(options);
        queue.settle(false);
        queue.restoreFocus();
        queue.restoreFocus();
        expect(trigger.focus).toHaveBeenCalledTimes(1);
    });

    it('restoreFocus skips a target that left the document', () => {
        const trigger = { isConnected: false, focus: vi.fn() };
        const queue = createConfirmQueue(() => trigger);
        void queue.ask(options);
        queue.settle(true);
        queue.restoreFocus();
        expect(trigger.focus).not.toHaveBeenCalled();
    });

    it('an explicit returnFocusTo wins over the active element', () => {
        const active = { isConnected: true, focus: vi.fn() };
        const explicit = { isConnected: true, focus: vi.fn() };
        const queue = createConfirmQueue(() => active);
        void queue.ask(options, explicit);
        queue.settle(false);
        queue.restoreFocus();
        expect(explicit.focus).toHaveBeenCalledTimes(1);
        expect(active.focus).not.toHaveBeenCalled();
    });
});
