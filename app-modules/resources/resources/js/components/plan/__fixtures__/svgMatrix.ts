import type { Point } from '../transform';

/**
 * Reads the `transform` attributes the scene renders (`translate() scale()`
 * for an unturned view, `matrix()` otherwise) back into affine matrices, so
 * a test can follow a point from a label's local frame through the world
 * `<g>` to the screen without trusting the code under test to say where it
 * landed.
 */
export type Affine = {
    a: number;
    b: number;
    c: number;
    d: number;
    e: number;
    f: number;
};

const IDENTITY: Affine = { a: 1, b: 0, c: 0, d: 1, e: 0, f: 0 };

function numbers(source: string): number[] {
    return source
        .trim()
        .split(/[\s,]+/)
        .map(Number);
}

export function parseTransform(attribute: string | null | undefined): Affine {
    if (!attribute) {
        return IDENTITY;
    }

    const matrix = /^matrix\(([^)]+)\)$/.exec(attribute);

    if (matrix) {
        const [a, b, c, d, e, f] = numbers(matrix[1]);

        return { a, b, c, d, e, f };
    }

    const plain = /^translate\(([^)]+)\) scale\(([^)]+)\)$/.exec(attribute);

    if (plain) {
        const [e, f] = numbers(plain[1]);
        const [s] = numbers(plain[2]);

        return { a: s, b: 0, c: 0, d: s, e, f };
    }

    throw new Error(`unsupported transform: ${attribute}`);
}

export function apply(m: Affine, p: Point): Point {
    return { x: m.a * p.x + m.c * p.y + m.e, y: m.b * p.x + m.d * p.y + m.f };
}

/** `outer` applied after `inner`. */
export function compose(outer: Affine, inner: Affine): Affine {
    return {
        a: outer.a * inner.a + outer.c * inner.b,
        b: outer.b * inner.a + outer.d * inner.b,
        c: outer.a * inner.c + outer.c * inner.d,
        d: outer.b * inner.c + outer.d * inner.d,
        e: outer.a * inner.e + outer.c * inner.f + outer.e,
        f: outer.b * inner.e + outer.d * inner.f + outer.f,
    };
}
