import { describe, expect, it, vi } from 'vitest';
import { feedbackPlan, playFeedback } from './feedback';

describe('feedbackPlan', () => {
    it('accept: one tone, one short buzz', () => {
        expect(feedbackPlan('accept', true)).toEqual({ tones: [880], vibrate: 60 });
    });

    it('refuse: two low tones, a double buzz', () => {
        expect(feedbackPlan('refuse', true)).toEqual({ tones: [220, 220], vibrate: [120, 80, 120] });
    });

    it('muting silences the tones but keeps the buzz', () => {
        expect(feedbackPlan('refuse', false)).toEqual({ tones: [], vibrate: [120, 80, 120] });
    });
});

describe('playFeedback', () => {
    it('vibrates through navigator.vibrate and never throws without audio', () => {
        const vibrate = vi.fn();

        expect(() => playFeedback('accept', true, { vibrate, audio: null })).not.toThrow();
        expect(vibrate).toHaveBeenCalledWith(60);
    });

    it('starts one oscillator per tone', () => {
        const oscillator = { connect: vi.fn(), start: vi.fn(), stop: vi.fn(), frequency: { value: 0 }, type: 'sine' };
        const gain = { connect: vi.fn(), gain: { value: 0 } };
        const audio = { currentTime: 0, destination: {}, createOscillator: () => oscillator, createGain: () => gain };

        playFeedback('refuse', true, { vibrate: undefined, audio: audio as never });

        expect(oscillator.start).toHaveBeenCalledTimes(2);
    });
});
