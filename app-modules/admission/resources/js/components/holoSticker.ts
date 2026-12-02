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

/** The brand's logo, ready to sit in the overprint tile: a data URL and its width per height. */
export type LogoMark = { src: string; ratio: number };

/** How tall the logo sits in the overprint, in tile units (the event mark is 34). */
const LOGO_HEIGHT = 40;

/**
 * The overprint tile: the event mark large, and beside it the brand's logo
 * (or, without one, its name in small letters), all tilted.
 */
export function overprintMask(
    eventMark: string | null | undefined,
    brandName: string | null | undefined,
    logo: LogoMark | null = null,
): string {
    const event = escapeXml((eventMark ?? '').toUpperCase());
    const brand = escapeXml((brandName ?? '').toUpperCase());
    const parts: string[] = [];

    if (event !== '') {
        parts.push(
            `<text x='6' y='52' font-size='34' letter-spacing='3'>${event}</text>`,
        );
    }

    if (logo !== null) {
        const width = Math.min(LOGO_HEIGHT * logo.ratio, 100).toFixed(1);
        parts.push(
            `<image href='${escapeXml(logo.src)}' x='150' y='${112 - LOGO_HEIGHT}' width='${width}' height='${LOGO_HEIGHT}' preserveAspectRatio='xMidYMid meet'/>`,
        );
    } else if (brand !== '') {
        parts.push(
            `<text x='120' y='112' font-size='17' letter-spacing='5'>${brand}</text>`,
        );
    }

    if (parts.length === 0) {
        return 'none';
    }

    return asCssUrl(
        "<svg xmlns='http://www.w3.org/2000/svg' width='260' height='150' viewBox='0 0 260 150'>" +
            "<g transform='rotate(-20 130 75)' font-family='system-ui,sans-serif' font-weight='900' fill='black'>" +
            parts.join('') +
            '</g></svg>',
    );
}

/** The largest logo file the overprint embeds; a bigger one keeps the brand's name instead. */
const LOGO_MAX_BYTES = 256 * 1024;

function readAsDataUrl(blob: Blob): Promise<string> {
    return new Promise((resolve, reject) => {
        const reader = new FileReader();
        reader.onload = () => resolve(String(reader.result));
        reader.onerror = () => reject(reader.error);
        reader.readAsDataURL(blob);
    });
}

function aspectOf(src: string): Promise<number> {
    return new Promise((resolve) => {
        const image = new Image();
        image.onload = () =>
            resolve(
                image.naturalWidth > 0 && image.naturalHeight > 0
                    ? image.naturalWidth / image.naturalHeight
                    : 1,
            );
        image.onerror = () => resolve(1);
        image.src = src;
    });
}

/**
 * The brand's logo for the overprint, fetched once in the browser and
 * embedded as a data URL: an SVG used as a mask cannot load anything itself.
 * Only its shape counts (the mask reads alpha), so either logo variant does.
 * Null, and the brand's name is printed instead, when there is no logo, it
 * cannot be fetched, is not an image or is larger than `LOGO_MAX_BYTES`.
 */
export async function loadLogoMark(
    url: string | null | undefined,
): Promise<LogoMark | null> {
    if (!url) {
        return null;
    }

    try {
        const response = await fetch(url, { credentials: 'same-origin' });

        if (!response.ok) {
            return null;
        }

        const blob = await response.blob();

        if (!blob.type.startsWith('image/') || blob.size > LOGO_MAX_BYTES) {
            return null;
        }

        const src = await readAsDataUrl(blob);

        return { src, ratio: await aspectOf(src) };
    } catch {
        return null;
    }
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
