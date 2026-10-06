import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createReadMarker } from './readMarker';

/**
 * Spec A7.1: read-marker writes are debounced to one per 10 s and never go
 * backwards. ULIDs order by time, so "newer" is "greater".
 */
describe('createReadMarker', () => {
    beforeEach(() => vi.useFakeTimers());
    afterEach(() => vi.useRealTimers());

    it('sends the first sighting at once and folds the next ten seconds into one trailing send of the newest', () => {
        const send = vi.fn<(id: string) => void>();
        const marker = createReadMarker(send);

        marker.seen('01A');
        expect(send).toHaveBeenCalledTimes(1);
        expect(send).toHaveBeenLastCalledWith('01A');

        marker.seen('01B');
        marker.seen('01C');
        vi.advanceTimersByTime(9_999);
        expect(send).toHaveBeenCalledTimes(1);

        vi.advanceTimersByTime(1);
        expect(send).toHaveBeenCalledTimes(2);
        expect(send).toHaveBeenLastCalledWith('01C');
    });

    it('never sends an older or the same id again', () => {
        const send = vi.fn<(id: string) => void>();
        const marker = createReadMarker(send);

        marker.seen('01C');
        vi.advanceTimersByTime(20_000);
        marker.seen('01B');
        marker.seen('01C');
        vi.advanceTimersByTime(20_000);

        expect(send).toHaveBeenCalledTimes(1);
    });

    it('sends what is pending on flush and nothing after dispose', () => {
        const send = vi.fn<(id: string) => void>();
        const marker = createReadMarker(send);

        marker.seen('01A');
        marker.seen('01B');
        marker.flush();
        expect(send).toHaveBeenLastCalledWith('01B');

        marker.seen('01C');
        marker.dispose();
        vi.advanceTimersByTime(20_000);
        expect(send).toHaveBeenCalledTimes(2);

        marker.seen('01D');
        marker.flush();
        vi.advanceTimersByTime(20_000);
        expect(send).toHaveBeenCalledTimes(2);
    });
});
