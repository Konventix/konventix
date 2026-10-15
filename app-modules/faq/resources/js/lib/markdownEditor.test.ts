import { describe, expect, it } from 'vitest';
import { insertImageMarkdown } from './markdownEditor';

describe('insertImageMarkdown', () => {
    it('inserts at the caret and puts the caret behind the image', () => {
        const result = insertImageMarkdown(
            'Vorher Nachher',
            7,
            7,
            '01HZX',
            'Plan',
        );
        expect(result.value).toBe('Vorher ![Plan](media:01HZX)Nachher');
        expect(result.caret).toBe(7 + '![Plan](media:01HZX)'.length);
    });
    it('replaces a selection and keeps brackets in the alt text from breaking the image', () => {
        expect(insertImageMarkdown('abc', 0, 3, '01HZX', 'a]b[c').value).toBe(
            '![a b c](media:01HZX)',
        );
    });
    it('starts the image on its own line when it follows text on the same line', () => {
        expect(insertImageMarkdown('Text', 4, 4, '01HZX', '').value).toBe(
            'Text\n\n![](media:01HZX)',
        );
    });
});
