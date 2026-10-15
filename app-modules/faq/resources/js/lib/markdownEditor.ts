/**
 * Splices an uploaded image into the answer's Markdown as
 * `![alt](media:<id>)`. Brackets and line breaks in the alt text would end
 * the image early, so they become spaces. When the caret sits directly behind
 * text on the same line (no space between), the image starts a paragraph of its own.
 */
export function insertImageMarkdown(
    value: string,
    selectionStart: number,
    selectionEnd: number,
    mediaId: string,
    alt: string,
): { value: string; caret: number } {
    const cleanAlt = alt.replace(/[[\]\r\n]/g, ' ').trim();
    const snippet = `![${cleanAlt}](media:${mediaId})`;

    const before = value.slice(0, selectionStart);
    const after = value.slice(selectionEnd);
    const lineStart = before.lastIndexOf('\n') + 1;
    const behindText = before.slice(lineStart).trim() !== '';
    const prefix = behindText && !/\s$/.test(before) ? '\n\n' : '';

    const next = `${before}${prefix}${snippet}${after}`;

    return {
        value: next,
        caret: before.length + prefix.length + snippet.length,
    };
}
