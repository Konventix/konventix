// Fails when a shell chunk app.blade.php hands to `@vite` has no key in the
// built manifest (#460). InertiaPageChunk::layoutPaths() lists them from
// app-modules/platform/src/Modules/inertia-layouts.json; a layout that a page
// also imports statically ends up in an anonymous chunk, `@vite` then throws
// and every page wearing that shell returns a 500. Run after `npm run build`.
//
// It also holds each shell to a ceiling on its preload closure (#653): the
// chunks `@vite` preloads for resources/js/app.ts plus the layout's chunks,
// followed through static imports, i.e. what every page of that layout loads
// before its own page chunk (the live <link rel="modulepreload"> count minus
// the page's own). One barrel import in a shell component once pulled 100
// chunks into every console page; this makes that a CI failure instead of a
// Lighthouse finding. Measured 2026-11-04 after AP3/AP4, ceilings keep about
// 10 % headroom: raise one only with a reason in the commit, and look at
// `python3 contrib/perf/closure.py` first (contrib/perf/README.md).
import { readFileSync } from 'node:fs';

const map = JSON.parse(
    readFileSync(
        'app-modules/platform/src/Modules/inertia-layouts.json',
        'utf8',
    ),
);
const manifest = JSON.parse(readFileSync('public/build/manifest.json', 'utf8'));
const paths = new Set([...Object.values(map.prefixes).flat(), ...map.default]);
const missing = [...paths].filter((path) => manifest[path] === undefined);

if (missing.length > 0) {
    console.error(
        'layout manifest check FAILED: not a key in public/build/manifest.json\n  ' +
            missing.join('\n  ') +
            '\nA page probably imports the layout statically; make it an input in vite.config.ts or import it lazily.',
    );
    process.exit(1);
}

const CEILINGS = {
    // [layout key in inertia-layouts.json, ceiling, measured]
    'admin/': [60, 57],
    'auth/': [24, 19],
    'settings/': [66, 60],
    default: [56, 51],
};

function closureSize(entries) {
    const seen = new Set();
    const stack = entries.filter((entry) => manifest[entry] !== undefined);

    while (stack.length > 0) {
        const key = stack.pop();

        if (seen.has(key)) {
            continue;
        }

        seen.add(key);
        stack.push(...(manifest[key].imports ?? []));
    }

    return seen.size;
}

// Per-page ceilings (#653): the same closure plus the page's own chunk and
// whatever it imports. Prefix order as in inertia-layouts.json, first match
// wins; PAGE_EXCEPTIONS names the pages that really are heavy (seating plan
// components, the competition board) with their own limit. Measured
// 2026-11-04 after the console groups in vite.config.ts; medians are admin 62,
// public 55. Ceilings keep ~8 % headroom.
const PAGE_CEILINGS = {
    // [prefix, ceiling, measured maximum without exceptions]
    'admin/': [76, 73],
    'auth/': [48, 45],
    'settings/': [75, 70],
    default: [86, 80],
};
const PAGE_EXCEPTIONS = {
    // page component: [ceiling, measured]
    'admin/seating/Unplaced': [120, 111],
    'admin/seating/PlanView': [105, 97],
    'admin/plans/Edit': [100, 93],
    'admin/seating/PlanBeamer': [98, 91],
    'admin/competitions/board/Board': [93, 86],
    // Built from many small cards shared with the create page (#746), measured in CI.
    'admin/competitions/Edit': [84, 78],
};

function pageChecks() {
    const failures = [];
    let count = 0;

    for (const key of Object.keys(manifest)) {
        const match = key.match(
            /^(?:resources\/js|app-modules\/.+?\/resources\/js)\/pages\/(.+)\.vue$/,
        );

        if (
            match === null ||
            (manifest[key].isEntry !== true &&
                manifest[key].isDynamicEntry !== true)
        ) {
            continue;
        }

        const component = match[1];
        const prefix =
            Object.keys(map.prefixes).find((p) => component.startsWith(p)) ??
            'default';
        const layoutPaths = map.prefixes[prefix] ?? map.default;
        const size = closureSize(['resources/js/app.ts', key, ...layoutPaths]);
        const ceiling = (PAGE_EXCEPTIONS[component] ??
            PAGE_CEILINGS[prefix])[0];

        count++;

        if (size > ceiling) {
            failures.push(`${component}: ${size} chunks, ceiling ${ceiling}`);
        }
    }

    console.log(`page preload closure: ${count} pages checked`);

    return failures;
}

const shells = { ...map.prefixes, default: map.default };
const tooBig = [];

for (const [name, layoutPaths] of Object.entries(shells)) {
    const ceiling = CEILINGS[name];

    if (ceiling === undefined) {
        tooBig.push(
            `${name}: no ceiling defined in CEILINGS (new layout group?)`,
        );
        continue;
    }

    const size = closureSize(['resources/js/app.ts', ...layoutPaths]);

    console.log(
        `layout preload closure ${name.padEnd(10)} ${size} chunks (ceiling ${ceiling[0]}, measured ${ceiling[1]})`,
    );

    if (size > ceiling[0]) {
        tooBig.push(`${name}: ${size} chunks, ceiling ${ceiling[0]}`);
    }
}

tooBig.push(...pageChecks());

if (tooBig.length > 0) {
    console.error(
        'layout preload ceiling FAILED (#653):\n  ' +
            tooBig.join('\n  ') +
            '\nA shell component (or, for a page, its own imports) probably imports a wayfinder barrel (@/routes/admin, @/actions/...) or a heavy module statically. See contrib/perf/README.md to find what the closure pulls in.',
    );
    process.exit(1);
}

console.log(`layout manifest check: ${paths.size} layout chunks keyed`);
