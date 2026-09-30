import { describe, expect, it, vi } from 'vitest';
import {
    feedbackPlan,
    getSoundEnabled,
    playFeedback,
    setSoundEnabled,
    unlockAudio,
} from './feedback';
import { getState, putState } from './store';

vi.mock('./store', () => ({ getState: vi.fn(), putState: vi.fn() }));

function fakeAudio(state?: string) {
    const oscillator = {
        connect: vi.fn(),
        start: vi.fn(),
        stop: vi.fn(),
        frequency: { value: 0 },
        type: 'sine',
    };
    const gain = { connect: vi.fn(), gain: { value: 0 } };

    return {
        oscillator,
        audio: {
            currentTime: 0,
            state,
            destination: {},
            createOscillator: () => oscillator,
            createGain: () => gain,
        },
    };
}

describe('feedbackPlan', () => {
    it('accept: one tone, one short buzz', () => {
        expect(feedbackPlan('accept', true)).toEqual({
            tones: [880],
            vibrate: 60,
        });
    });

    it('refuse: two low tones, a double buzz', () => {
        expect(feedbackPlan('refuse', true)).toEqual({
            tones: [220, 220],
            vibrate: [120, 80, 120],
        });
    });

    it('muting silences the tones but keeps the buzz', () => {
        expect(feedbackPlan('refuse', false)).toEqual({
            tones: [],
            vibrate: [120, 80, 120],
        });
    });
});

describe('playFeedback', () => {
    it('vibrates through navigator.vibrate and never throws without audio', () => {
        const vibrate = vi.fn();

        expect(() =>
            playFeedback('accept', true, { vibrate, audio: null }),
        ).not.toThrow();
        expect(vibrate).toHaveBeenCalledWith(60);
    });

    it('starts one oscillator per tone', () => {
        const oscillator = {
            connect: vi.fn(),
            start: vi.fn(),
            stop: vi.fn(),
            frequency: { value: 0 },
            type: 'sine',
        };
        const gain = { connect: vi.fn(), gain: { value: 0 } };
        const audio = {
            currentTime: 0,
            destination: {},
            createOscillator: () => oscillator,
            createGain: () => gain,
        };

        playFeedback('refuse', true, {
            vibrate: undefined,
            audio: audio as never,
        });

        expect(oscillator.start).toHaveBeenCalledTimes(2);
    });
});

describe('playFeedback silence', () => {
    it('muted: starts no oscillator', () => {
        const { audio, oscillator } = fakeAudio('running');

        playFeedback('refuse', false, {
            vibrate: undefined,
            audio: audio as never,
        });

        expect(oscillator.start).not.toHaveBeenCalled();
    });

    it('suspended context: schedules nothing so tones do not pile up', () => {
        const { audio, oscillator } = fakeAudio('suspended');

        playFeedback('accept', true, {
            vibrate: undefined,
            audio: audio as never,
        });

        expect(oscillator.start).not.toHaveBeenCalled();
    });
});

describe('unlockAudio', () => {
    it('resumes the context', () => {
        const resume = vi.fn(async () => undefined);

        unlockAudio({ resume });

        expect(resume).toHaveBeenCalledTimes(1);
    });

    it('does not throw without audio, without resume, or when resume throws', () => {
        expect(() => unlockAudio(null)).not.toThrow();
        expect(() => unlockAudio({})).not.toThrow();
        expect(() =>
            unlockAudio({
                resume: () => {
                    throw new Error('x');
                },
            }),
        ).not.toThrow();
    });
});

describe('sound toggle', () => {
    it('defaults to on', async () => {
        vi.mocked(getState).mockResolvedValue(undefined);

        expect(await getSoundEnabled()).toBe(true);
        expect(getState).toHaveBeenCalledWith('sound_enabled');
    });

    it('stores and reads back the choice', async () => {
        let stored: unknown;
        vi.mocked(putState).mockImplementation(
            async (_k, v) => ((stored = v), 1),
        );
        vi.mocked(getState).mockImplementation(async () => stored as never);

        await setSoundEnabled(false);

        expect(putState).toHaveBeenCalledWith('sound_enabled', false);
        expect(await getSoundEnabled()).toBe(false);
    });
});
