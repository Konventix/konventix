import { readFileSync, writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';

/**
 * GitLab #746: two frontend rules from CLAUDE_extra.md, enforced as ratchets.
 *
 * 1. No hand-written types for backend data in Vue. Backend shapes come from
 *    the generated `Konventix.*` types. A scan cannot tell a backend shape
 *    from a local UI type, so it counts every `interface` and object `type`
 *    in a `<script>` block per file; a local UI type carries
 *    `// local-type: <reason>` on its line or the line above and is not
 *    counted. `defineProps<{ ... }>` is NOT counted: props are the component's
 *    own contract, and the generated type goes inside it (`defineProps<{ row:
 *    Konventix.X }>`), so counting them would punish the right pattern.
 * 2. A page stays under about 300 lines: extract components. A page already
 *    over must not grow; a new page must not pass 300.
 *
 * The cases that existed on 2026-11-06 are recorded per file in
 * tests/Baselines/. Counts only go down: a file above its baseline fails, a
 * file below it fails too until the baseline is lowered. To update after a
 * fix: `UPDATE_GUARD_BASELINES=1 npx vitest run resources/js/lib/frontendRatchet.test.ts`
 * and commit tests/Baselines/. Never raise a number to get green.
 */
const sources = import.meta.glob<string>(
    ['/resources/js/**/*.vue', '/app-modules/*/resources/js/**/*.vue'],
    { query: '?raw', import: 'default', eager: true },
);

const root = fileURLToPath(new URL('../../../', import.meta.url));
const update = process.env.UPDATE_GUARD_BASELINES === '1';
const pageLimit = 300;

function readBaseline(file: string): Record<string, number> {
    const out: Record<string, number> = {};

    for (const line of readFileSync(`${root}tests/Baselines/${file}`, 'utf8')
        .split('\n')
        .filter(Boolean)) {
        const [path, count] = line.split('\t');
        out[path] = Number(count);
    }

    return out;
}

function ratchet(
    file: string,
    current: Record<string, number>,
    riseHint: string,
    fallHint: string,
): void {
    const sorted = Object.fromEntries(
        Object.entries(current).sort(([a], [b]) => (a < b ? -1 : 1)),
    );

    if (update) {
        writeFileSync(
            `${root}tests/Baselines/${file}`,
            Object.entries(sorted)
                .map(([p, n]) => `${p}\t${n}\n`)
                .join(''),
        );
    }

    const baseline = readBaseline(file);
    const rose: string[] = [];
    const fell: string[] = [];

    for (const path of new Set([
        ...Object.keys(sorted),
        ...Object.keys(baseline),
    ])) {
        const now = sorted[path] ?? 0;
        const was = baseline[path] ?? 0;

        if (now > was) {
            rose.push(`${path}: ${was} -> ${now}`);
        } else if (now < was) {
            fell.push(`${path}: ${was} -> ${now}`);
        }
    }

    expect(Object.keys(baseline).length).toBeGreaterThan(0);
    expect(rose, riseHint).toEqual([]);
    expect(fell, fallHint).toEqual([]);
}

function scriptBlocks(source: string): string[] {
    return [...source.matchAll(/<script[^>]*>([\s\S]*?)<\/script>/g)].map(
        (m) => m[1],
    );
}

const typeDeclaration =
    /^\s*(export\s+)?(interface\s+\w+|type\s+\w+(<[^=]*>)?\s*=\s*\{)/;

function localTypeCount(source: string): number {
    let count = 0;

    for (const block of scriptBlocks(source)) {
        const lines = block.split('\n');

        lines.forEach((line, i) => {
            if (!typeDeclaration.test(line)) {
                return;
            }

            if (line.includes('local-type:')) {
                return;
            }

            if (i > 0 && lines[i - 1].includes('local-type:')) {
                return;
            }

            count++;
        });
    }

    return count;
}

const relative = (file: string): string => file.replace(/^\//, '');

describe('frontend ratchets (#746)', () => {
    it('writes no new hand-typed backend shape in a Vue script', () => {
        expect(Object.keys(sources).length).toBeGreaterThan(100);

        const current: Record<string, number> = {};

        for (const [file, source] of Object.entries(sources)) {
            const count = localTypeCount(source);

            if (count > 0) {
                current[relative(file)] = count;
            }
        }

        ratchet(
            'vue-types.txt',
            current,
            'A hand-written interface/type for backend data: use the generated Konventix.* type (resources/js/types/generated, `kvx types`) instead. A purely local UI type gets "// local-type: <reason>" on its line or the line above. Do NOT raise the baseline.',
            'A hand-written type is gone: lower tests/Baselines/vue-types.txt (UPDATE_GUARD_BASELINES=1 npx vitest run resources/js/lib/frontendRatchet.test.ts, then commit the file).',
        );
    });

    it('keeps pages under about 300 lines and never lets a long one grow', () => {
        const current: Record<string, number> = {};

        for (const [file, source] of Object.entries(sources)) {
            if (!/\/resources\/js\/pages\//.test(file)) {
                continue;
            }

            const lines = source.replace(/\n$/, '').split('\n').length;

            if (lines > pageLimit) {
                current[relative(file)] = lines;
            }
        }

        ratchet(
            'page-lines.txt',
            current,
            `A page passed ${pageLimit} lines or a long page grew: extract components (CLAUDE_extra.md, ~300 lines). Do NOT raise the baseline.`,
            `A long page shrank or dropped under ${pageLimit}: lower tests/Baselines/page-lines.txt (UPDATE_GUARD_BASELINES=1 npx vitest run resources/js/lib/frontendRatchet.test.ts, then commit the file).`,
        );
    });
});
