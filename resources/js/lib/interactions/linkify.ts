/**
 * Plain-text comments with safe links (D-INT-03): only `http://` and
 * `https://` become links; everything is rendered as text nodes, never as
 * HTML, so there is nothing to sanitise. Trailing sentence punctuation and
 * an unbalanced closing parenthesis stay text.
 */
export type Segment =
    | { kind: 'text'; text: string }
    | { kind: 'link'; text: string; href: string };

const URL_PATTERN = /https?:\/\/[^\s<>"']+/g;
const TRAILING = /[.,;:!?]+$/;

export function linkify(body: string): Segment[] {
    const segments: Segment[] = [];
    let last = 0;

    for (const match of body.matchAll(URL_PATTERN)) {
        let url = match[0];
        const start = match.index ?? 0;

        url = url.replace(TRAILING, '');

        if (
            url.endsWith(')') &&
            (url.match(/\(/g) ?? []).length < (url.match(/\)/g) ?? []).length
        ) {
            url = url.slice(0, -1);
        }

        if (start > last) {
            segments.push({ kind: 'text', text: body.slice(last, start) });
        }

        segments.push({ kind: 'link', text: url, href: url });
        last = start + url.length;
    }

    if (last < body.length) {
        segments.push({ kind: 'text', text: body.slice(last) });
    }

    return mergeText(segments);
}

function mergeText(segments: Segment[]): Segment[] {
    return segments.reduce<Segment[]>((merged, segment) => {
        const previous = merged.at(-1);

        if (previous?.kind === 'text' && segment.kind === 'text') {
            merged[merged.length - 1] = {
                kind: 'text',
                text: previous.text + segment.text,
            };
        } else {
            merged.push(segment);
        }

        return merged;
    }, []);
}
