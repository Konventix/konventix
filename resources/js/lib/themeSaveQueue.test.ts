import { describe, expect, it } from 'vitest';
import { finishSave, idleSaves, requestSave } from './themeSaveQueue';

/**
 * Arrow keys on a native radio group fire a change per key. The newest value
 * must never be dropped while a save is running, and nothing is sent twice.
 */
describe('theme save queue', () => {
    it('sends the first request at once', () => {
        const step = requestSave(idleSaves, 'a');

        expect(step.send).toEqual({ value: 'a' });
        expect(step.state.inFlight).toEqual({ value: 'a' });
    });

    it('holds the newest value during a save and sends it afterwards', () => {
        let step = requestSave(idleSaves, 'a');
        step = requestSave(step.state, 'b');
        step = requestSave(step.state, null);

        expect(step.send).toBeNull();

        const done = finishSave(step.state);

        expect(done.send).toEqual({ value: null });
        expect(finishSave(done.state).send).toBeNull();
    });

    it('does not resend the value that was just saved', () => {
        let step = requestSave(idleSaves, 'a');
        step = requestSave(step.state, 'b');
        step = requestSave(step.state, 'a');

        expect(finishSave(step.state).send).toBeNull();
    });
});
