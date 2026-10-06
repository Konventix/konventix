import { describe, expect, it } from 'vitest';
import { effectiveMode, startMode } from './manualServerMode';

describe('manualServerMode', () => {
    it('keeps the chosen mode while the catalogue has servers', () => {
        expect(effectiveMode('catalogue', 2)).toBe('catalogue');
        expect(effectiveMode('details', 2)).toBe('details');
    });

    it('falls back to the typed form when the catalogue is empty', () => {
        expect(effectiveMode('catalogue', 0)).toBe('details');
        expect(effectiveMode('details', 0)).toBe('details');
    });

    it('opens on the catalogue only when it has servers', () => {
        expect(startMode(1)).toBe('catalogue');
        expect(startMode(0)).toBe('details');
    });
});
