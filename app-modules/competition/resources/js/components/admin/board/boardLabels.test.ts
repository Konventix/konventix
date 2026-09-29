import { describe, expect, it } from 'vitest';
import { blockingClass, slackChip, slackClass } from './boardLabels';

describe('board labels', () => {
    it('prints slack as a signed hours:minutes chip', () => {
        expect(slackChip(102)).toBe('+1:42');
        expect(slackChip(-18)).toBe('−0:18');
        expect(slackChip(0)).toBe('+0:00');
    });

    it('colours slack and blocking on semantic tokens only', () => {
        expect(slackClass('critical')).toContain('bg-danger');
        expect(slackClass('ahead')).toContain('bg-success');
        expect(slackClass(null)).toContain('bg-surface-muted');
        expect(blockingClass(0.1)).toBe('bg-surface-muted');
        expect(blockingClass(0.3)).toBe('bg-warning');
        expect(blockingClass(0.6)).toBe('bg-danger');
    });
});
