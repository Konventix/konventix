import { describe, expect, it } from 'vitest';
import source from './Show.vue?raw';

describe('registration detail page', () => {
    it('keeps the detail grid inside a phone screen', () => {
        expect(source).toContain('grid grid-cols-1 gap-6 lg:grid-cols-3');
        expect(source).toContain('wrap-anywhere');
    });
});
