import { describe, expect, it } from 'vitest';
import source from './MarkdownEditor.vue?raw';

describe('MarkdownEditor markup', () => {
    it('makes the preview panel focusable', () => {
        const panel = source.match(
            /<div[^>]*?-panel-preview[^>]*?role="tabpanel"[^>]*?>/s,
        );

        expect(panel).not.toBeNull();
        expect(panel![0]).toContain('tabindex="0"');
    });
});
