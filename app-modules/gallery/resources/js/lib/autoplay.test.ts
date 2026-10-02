import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createAutoplay } from './autoplay';

describe('createAutoplay', () => {
    beforeEach(() => {
        vi.useFakeTimers();
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    function setup(enabled = true) {
        const tick = vi.fn();
        const autoplay = createAutoplay(tick);

        autoplay.configure({ enabled, intervalSeconds: 5 });

        return { tick, autoplay };
    }

    it('does not start before mount (server rendering)', () => {
        const { tick, autoplay } = setup();

        vi.advanceTimersByTime(20000);

        expect(tick).not.toHaveBeenCalled();
        expect(autoplay.running).toBe(false);
    });

    it('starts on mount without any interaction and ticks every interval', () => {
        const { tick, autoplay } = setup();

        autoplay.mount();
        vi.advanceTimersByTime(15000);

        expect(tick).toHaveBeenCalledTimes(3);
    });

    it('never starts when autoplay is off or motion is reduced', () => {
        const off = setup(false);
        off.autoplay.mount();
        const reduced = setup();
        reduced.autoplay.setReducedMotion(true);
        reduced.autoplay.mount();

        vi.advanceTimersByTime(20000);

        expect(off.tick).not.toHaveBeenCalled();
        expect(reduced.tick).not.toHaveBeenCalled();
    });

    it('pauses on hover, focus and the button, and resumes when all are released', () => {
        const { tick, autoplay } = setup();

        autoplay.mount();
        autoplay.setHovered(true);
        autoplay.setFocused(true);
        autoplay.setPaused(true);
        vi.advanceTimersByTime(20000);
        expect(tick).not.toHaveBeenCalled();

        autoplay.setHovered(false);
        autoplay.setFocused(false);
        vi.advanceTimersByTime(20000);
        expect(tick).not.toHaveBeenCalled();

        autoplay.setPaused(false);
        vi.advanceTimersByTime(5000);
        expect(tick).toHaveBeenCalledTimes(1);
    });

    it('restarts with a new interval and stops on unmount', () => {
        const { tick, autoplay } = setup();

        autoplay.mount();
        autoplay.configure({ enabled: true, intervalSeconds: 10 });
        vi.advanceTimersByTime(5000);
        expect(tick).not.toHaveBeenCalled();

        vi.advanceTimersByTime(5000);
        expect(tick).toHaveBeenCalledTimes(1);

        autoplay.unmount();
        vi.advanceTimersByTime(30000);
        expect(tick).toHaveBeenCalledTimes(1);
    });

    it('reports running changes', () => {
        const changes: boolean[] = [];
        const autoplay = createAutoplay(
            () => {},
            (running) => changes.push(running),
        );

        autoplay.configure({ enabled: true, intervalSeconds: 5 });
        autoplay.mount();
        autoplay.setHovered(true);
        autoplay.setHovered(false);

        expect(changes).toEqual([true, false, true]);
    });
});
