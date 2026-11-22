/**
 * The two printed layers of the holo ticket (#824), as SVG tiles used as CSS
 * masks. A mask reads only alpha, so the shapes are drawn in plain black and
 * the colour comes from the theme tokens painted behind them (ADR-0008).
 */

function escapeXml(text: string): string {
    return text
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/'/g, '&apos;');
}

function asCssUrl(svg: string): string {
    return `url("data:image/svg+xml;utf8,${encodeURIComponent(svg)}")`;
}

/** The overprint tile: the event mark large, the brand name small, both tilted. */
export function overprintMask(
    eventMark: string | null | undefined,
    brandName: string | null | undefined,
): string {
    const event = escapeXml((eventMark ?? '').toUpperCase());
    const brand = escapeXml((brandName ?? '').toUpperCase());

    if (event === '' && brand === '') {
        return 'none';
    }

    return asCssUrl(
        "<svg xmlns='http://www.w3.org/2000/svg' width='260' height='150' viewBox='0 0 260 150'>" +
            "<g transform='rotate(-20 130 75)' font-family='system-ui,sans-serif' font-weight='900' fill='black'>" +
            `<text x='6' y='52' font-size='34' letter-spacing='3'>${event}</text>` +
            `<text x='120' y='112' font-size='17' letter-spacing='5'>${brand}</text>` +
            '</g></svg>',
    );
}

/** A small seeded generator (mulberry32), so the scatter is the same on every render. */
function seeded(seed: number): () => number {
    let state = seed >>> 0;

    return () => {
        state = (state + 0x6d2b79f5) >>> 0;
        let t = state;
        t = Math.imul(t ^ (t >>> 15), t | 1);
        t ^= t + Math.imul(t ^ (t >>> 7), t | 61);

        return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
    };
}

export const GLITTER_TILE = 240;

/**
 * The glitter tile: rings and dots of several sizes scattered at random over
 * a square, like the specks of a holo glitter foil. Fixed by its seed.
 */
export function glitterMask(seed = 32, count = 90): string {
    const random = seeded(seed);
    const shapes: string[] = [];

    for (let i = 0; i < count; i++) {
        const x = (random() * GLITTER_TILE).toFixed(1);
        const y = (random() * GLITTER_TILE).toFixed(1);

        if (random() < 0.6) {
            const r = (1.6 + random() * 3).toFixed(1);
            const width = (0.9 + random() * 0.8).toFixed(1);
            shapes.push(
                `<circle cx='${x}' cy='${y}' r='${r}' fill='none' stroke='black' stroke-width='${width}'/>`,
            );
        } else {
            const r = (0.8 + random() * 1.8).toFixed(1);
            shapes.push(`<circle cx='${x}' cy='${y}' r='${r}' fill='black'/>`);
        }
    }

    return asCssUrl(
        `<svg xmlns='http://www.w3.org/2000/svg' width='${GLITTER_TILE}' height='${GLITTER_TILE}' viewBox='0 0 ${GLITTER_TILE} ${GLITTER_TILE}'>` +
            shapes.join('') +
            '</svg>',
    );
}

/** The glitter every ticket wears: one tile, built once. */
export const GLITTER_MASK = glitterMask();
