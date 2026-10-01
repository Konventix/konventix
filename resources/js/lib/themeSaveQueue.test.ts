import { describe, expect, it } from 'vitest';
import {
    failSave,
    finishSave,
    idleSaves,
    requestSave,
    shownChoice,
} from './themeSaveQueue';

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

    it('shows the newest requested value, and the saved one when idle', () => {
        expect(shownChoice(idleSaves, 'saved')).toBe('saved');

        let step = requestSave(idleSaves, 'a');

        expect(shownChoice(step.state, 'saved')).toBe('a');

        step = requestSave(step.state, null);

        expect(shownChoice(step.state, 'saved')).toBeNull();

        step = requestSave(step.state, 'c');

        expect(shownChoice(step.state, 'saved')).toBe('c');
    });

    it('falls back to the saved value and sends nothing after a failure', () => {
        const step = requestSave(idleSaves, 'a');

        requestSave(step.state, 'b');

        const failed = failSave();

        expect(shownChoice(failed, 'saved')).toBe('saved');
        expect(finishSave(failed).send).toBeNull();
    });
});
