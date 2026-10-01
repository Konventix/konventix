// Fails when the door's service worker would not precache a file the offline
// entrance client needs to boot. Run after `npm run build` (the MR pipeline
// does, in test:php): walks the `entrance-client` entry's static-import
// closure in public/build/manifest.json and matches every file against
// resources/js/entrance/precache.json, the list vite.config.ts hands to workbox.
// Dynamic imports are left out except the lazy QR fallback and what it needs.
import { existsSync, readFileSync, realpathSync } from 'node:fs';
import { pathToFileURL } from 'node:url';

const ENTRY = 'resources/js/entrance/entrance-client.ts';
const LAZY_BUT_PRECACHED = /(^|\/)fallbackDecoder\.ts$/;

/** `*` within a segment and `{a,b}` alternatives, the subset the patterns use. */
export function globToRegExp(glob) {
    let source = '';
    let depth = 0;

    for (const char of glob) {
        if (char === '*') {
            source += '[^/]*';
        } else if (char === '{') {
            depth += 1;
            source += '(?:';
        } else if (char === '}') {
            depth -= 1;
            source += ')';
        } else if (char === ',' && depth > 0) {
            source += '|';
        } else {
            source += char.replace(/[.+?^$()|[\]\\]/g, '\\$&');
        }
    }

    return new RegExp(`^${source}$`);
}

/** Every file (relative to public/build) the entry needs to boot and decode offline. */
export function entryClosure(manifest) {
    const files = new Set();
    const seen = new Set();

    function visit(key, followDynamic) {
        if (seen.has(key) || manifest[key] === undefined) {
            return;
        }

        seen.add(key);
        const chunk = manifest[key];

        files.add(chunk.file);
        (chunk.css ?? []).forEach((file) => files.add(file));
        (chunk.assets ?? []).forEach((file) => files.add(file));
        (chunk.imports ?? []).forEach((next) => visit(next, followDynamic));

        for (const next of chunk.dynamicImports ?? []) {
            if (LAZY_BUT_PRECACHED.test(next)) {
                visit(next, true);
            }
        }
    }

    visit(ENTRY, false);

    return files;
}

export function uncovered(manifest, globPatterns) {
    const matchers = globPatterns.map((pattern) =>
        globToRegExp(pattern.replace(/^build\//, '')),
    );

    return [...entryClosure(manifest)].filter(
        (file) => !matchers.some((matcher) => matcher.test(file)),
    );
}

const invokedAsScript =
    process.argv[1] !== undefined &&
    import.meta.url === pathToFileURL(realpathSync(process.argv[1])).href;

if (invokedAsScript) {
    const manifestPath =
        process.env.PRECACHE_MANIFEST ?? 'public/build/manifest.json';

    if (!existsSync(manifestPath)) {
        console.error(
            `entrance precache check: ${manifestPath} is missing (run npm run build first)`,
        );
        process.exit(1);
    }

    const manifest = JSON.parse(readFileSync(manifestPath, 'utf8'));

    if (manifest[ENTRY] === undefined) {
        console.error(
            `entrance precache check: ${ENTRY} is not in the manifest`,
        );
        process.exit(1);
    }

    const { globPatterns } = JSON.parse(
        readFileSync('resources/js/entrance/precache.json', 'utf8'),
    );
    const missing = uncovered(manifest, globPatterns);

    if (missing.length > 0) {
        console.error(
            'entrance precache check FAILED: the door service worker does not precache\n  ' +
                missing.join('\n  ') +
                '\nAdd a pattern to resources/js/entrance/precache.json.',
        );
        process.exit(1);
    }

    console.log(
        `entrance precache check: ${entryClosure(manifest).size} files covered`,
    );

    // The built door manifest must stay installable (#387): browsers offer
    // "Install" only with a square icon of at least 144 px and purpose any.
    const webManifestPath =
        process.env.ENTRANCE_WEBMANIFEST ?? 'public/build/entrance.webmanifest';
    const webManifest = JSON.parse(readFileSync(webManifestPath, 'utf8'));
    const installable = (webManifest.icons ?? []).filter(
        (icon) =>
            (icon.purpose ?? 'any').split(' ').includes('any') &&
            (icon.sizes ?? '').split(' ').some((size) => {
                const [width, height] = size.split('x').map(Number);

                return width === height && width >= 144;
            }),
    );

    if (installable.length === 0) {
        console.error(
            `entrance manifest check FAILED: ${webManifestPath} has no square icon of at least 144 px with purpose any.\n` +
                'Browsers will not offer to install the door app; add icons in resources/js/entrance/webmanifest.json.',
        );
        process.exit(1);
    }

    console.log(
        `entrance manifest check: ${installable.length} installable icon(s)`,
    );

    // The worker is served from the site root (EntranceClientAssetController)
    // and nothing else of public/build is: a worker that imports a second
    // file (the workbox runtime) 404s on it and never starts — no offline
    // cache, no SKIP_WAITING handler (#392). It must be self-contained and
    // must answer the update prompt.
    const workerPath = process.env.ENTRANCE_SW ?? 'public/build/entrance-sw.js';
    const worker = readFileSync(workerPath, 'utf8');
    const problems = [];

    if (/importScripts\s*\(|workbox-[0-9a-f]{8}\.js/.test(worker)) {
        problems.push(
            'it imports another script (set workbox.inlineWorkboxRuntime)',
        );
    }

    if (!worker.includes('SKIP_WAITING')) {
        problems.push(
            'it has no SKIP_WAITING handler, so "Update" could never take effect',
        );
    }

    if (/createHandlerBoundToURL\(\s*["']index\.html["']/.test(worker)) {
        problems.push(
            'it binds navigations to index.html, which is not precached (set navigateFallback: null)',
        );
    }

    if (problems.length > 0) {
        console.error(
            `entrance worker check FAILED: ${workerPath}\n  ` +
                problems.join('\n  '),
        );
        process.exit(1);
    }

    console.log('entrance worker check: self-contained, answers SKIP_WAITING');
}
