// Fails when a shell chunk app.blade.php hands to `@vite` has no key in the
// built manifest (#460). InertiaPageChunk::layoutPaths() lists them from
// app-modules/platform/src/Modules/inertia-layouts.json; a layout that a page
// also imports statically ends up in an anonymous chunk, `@vite` then throws
// and every page wearing that shell returns a 500. Run after `npm run build`.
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

console.log(`layout manifest check: ${paths.size} layout chunks keyed`);
