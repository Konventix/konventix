import { describe, expect, it } from 'vitest';
import { pushState } from './boardPush';

describe('board push state (#374, D-RVB-06)', () => {
    it('is up only while connected and subscribed', () => {
        expect(pushState(true, 'connected')).toBe('up');
    });

    it('is down while the socket is anything but connected', () => {
        expect(pushState(true, 'connecting')).toBe('down');
        expect(pushState(true, 'reconnecting')).toBe('down');
        expect(pushState(true, 'disconnected')).toBe('down');
        expect(pushState(true, 'failed')).toBe('down');
    });

    it('is down while connected but not (or no longer) subscribed', () => {
        expect(pushState(false, 'connected')).toBe('down');
    });
});
