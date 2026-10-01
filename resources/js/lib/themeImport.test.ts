import { describe, expect, it } from 'vitest';
import { fileFromChange, firstImportError } from './themeImport';

describe('firstImportError', () => {
    it('is undefined without errors', () => {
        expect(firstImportError({})).toBeUndefined();
        expect(firstImportError({ file: undefined })).toBeUndefined();
    });

    it('shows a file error as it is', () => {
        expect(firstImportError({ file: 'Not JSON.' })).toBe('Not JSON.');
    });

    it('prefixes the field of any other error', () => {
        expect(firstImportError({ 'tokens.accent': 'Too faint.' })).toBe(
            'tokens.accent: Too faint.',
        );
    });
});

describe('fileFromChange', () => {
    it('takes the first chosen file, or null', () => {
        const file = new File(['{}'], 'theme.json');

        expect(
            fileFromChange({ target: { files: [file] } } as unknown as Event),
        ).toBe(file);
        expect(
            fileFromChange({ target: { files: [] } } as unknown as Event),
        ).toBeNull();
    });
});
