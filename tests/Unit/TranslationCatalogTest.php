<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/*
|--------------------------------------------------------------------------
| One catalog per module, and every catalog complete (ADR-0068 §9)
|--------------------------------------------------------------------------
|
| A key the source uses must exist in a shipped catalog, a key no source uses
| must not linger, and one English sentence must not carry two Germans across
| modules. A grep is blunt; blunt is what keeps a sweep swept (see
| DateTimeRenderingTest).
|
| What counts as "the source uses a key":
|
| - a literal first argument to `__`, `trans`, `trans_choice`, `wTrans`,
|   `transChoice`, `wTransChoice`, `$t` or `$tChoice` in any PHP, Blade, Vue
|   or TS file — template attributes included (`:label="$t('Save')"`), and
|   the offline entrance client's own `t()` under resources/js/entrance;
| - for the stale check only, a registered label: any string literal in a
|   module's PHP source (`app-modules/<module>/src`), in the shell's
|   `resources/js/lib` helpers (tests excluded) and in AdminSidebar.vue, and
|   a static `title="…"` / `description="…"` attribute in a Vue template
|   (plus the framework's own error views, which call `__('Forbidden')` &
|   co.). Navigation items, hub cards, block types, token catalogs, settings
|   sections, cookie declarations and exception messages hand an English
|   label on, and a page renders it as `$t(item.title)` or `__($label)` — a
|   dynamic key no call-site grep can follow. A stale check that cannot see
|   those would delete real translations, so a catalog key counts as used
|   when one of those sources spells it as a literal (a literal split with
|   `.` / `+` across lines is rejoined first), or when it is an admin
|   sidebar group label derived from a module directory name. Any other
|   literal — a Vue page's prop default, a test fixture — does not keep a
|   line alive. This makes the stale check lenient, never the missing-key
|   check.
|
| Laravel's own group files (lang/<locale>/auth.php, …) and package
| namespaces (`pkg::key`) are not JSON catalogs and are skipped.
*/

function catalogTestRoot(string $to = ''): string
{
    return rtrim(dirname(__DIR__, 2).'/'.$to, '/');
}

/** @return array<string, array<string, string>> path => catalog */
function catalogTestCatalogs(string $locale): array
{
    $files = [
        ...(glob(catalogTestRoot("lang/{$locale}.json")) ?: []),
        ...(glob(catalogTestRoot("app-modules/*/lang/{$locale}.json")) ?: []),
    ];
    $out = [];

    foreach ($files as $file) {
        $out[substr($file, strlen(catalogTestRoot()) + 1)] = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    }

    return $out;
}

/** @return Finder the PHP, Vue and TS sources that may speak */
function catalogTestSources(): Finder
{
    return (new Finder)->files()
        ->in([catalogTestRoot('app'), catalogTestRoot('app-modules'), catalogTestRoot('resources')])
        ->exclude(['node_modules', 'vendor', 'tests', 'lang'])
        // Wayfinder's generated TS, by path: a module's own `routes/` or
        // `src/Actions/` is source, not generated output.
        ->notPath(['#^js/(?:wayfinder|actions|routes)/#'])
        ->name(['*.php', '*.vue', '*.ts']);
}

/** Laravel group-file keys (`auth.failed`) and package keys (`pkg::key`). */
function catalogTestIsNonCatalogKey(string $key): bool
{
    if (str_contains($key, '::')) {
        return true;
    }

    if (preg_match('/^([a-z_]+)\.[a-z_.]+$/', $key, $m)) {
        return is_file(catalogTestRoot("lang/en/{$m[1]}.php")) || is_file(catalogTestRoot("lang/de/{$m[1]}.php"));
    }

    return false;
}

/**
 * The keys a translation call in `$contents` spells as a literal — a quoted
 * string, or a backtick template literal with no `${}` interpolation (M4,
 * #338): `` $t(`Save`) `` reads exactly like `$t('Save')`, so it is a plain
 * key like any other. One WITH interpolation is a dynamic key no grep can
 * follow (see the file header) — the `(?!`|\$\{)` guard below stops the
 * backtick alternative from matching at all once it hits a `${`, rather
 * than capturing the literal `${…}` text as if that were the key.
 *
 * Exposed standalone (not only through `catalogTestUsedKeys()`, which
 * caches across every real source file) so a test can pin the backtick
 * behaviour against a small inline snippet instead of a real file.
 *
 * @return array<string, true>
 */
function catalogTestKeysInSource(string $contents, bool $entrance = false): array
{
    $functions = '__|trans|wTrans|transChoice|wTransChoice|trans_choice|\$t|\$tChoice';
    $functions = $entrance ? "{$functions}|t" : $functions;
    $quoted = '([\'"])((?:\\\\.|(?!\1).)*)\1';
    $templateLiteral = '`((?:\\\\.|(?!`|\$\{).)*)`';
    $literal = "(?:{$quoted}|{$templateLiteral})";
    $boundary = $entrance ? '(?<![\\w$.])' : '(?<![\\w$])';
    $regex = "/{$boundary}(?:{$functions})\\(\\s*{$literal}/";
    $keys = [];

    if (preg_match_all($regex, $contents, $m)) {
        foreach ($m[1] as $i => $quote) {
            $key = stripcslashes($quote !== '' ? $m[2][$i] : $m[3][$i]);

            if (! catalogTestIsNonCatalogKey($key)) {
                $keys[$key] = true;
            }
        }
    }

    return $keys;
}

/** @return array<string, true> every literal key passed to a translation call */
function catalogTestUsedKeys(): array
{
    static $cache = null;

    if ($cache !== null) {
        return $cache;
    }

    $keys = [];

    foreach (catalogTestSources() as $file) {
        $entrance = str_contains($file->getPathname(), '/resources/js/entrance/');
        $keys += catalogTestKeysInSource($file->getContents(), $entrance);
    }

    return $cache = $keys;
}

/**
 * The literals a registered label can come from (see header), plus the admin
 * sidebar's module group labels: every string literal in a module's PHP
 * source, in the shell's `resources/js/lib` helpers and in AdminSidebar.vue,
 * and a Vue template's static `title="…"` / `description="…"` attribute,
 * which the component renders through `$t()`. The framework's own error
 * views call `__('Forbidden')` & co. No other literal counts.
 *
 * @return array<string, true>
 */
function catalogTestSourceLiterals(): array
{
    static $cache = null;

    if ($cache !== null) {
        return $cache;
    }

    $literals = [];
    $sources = [
        ...iterator_to_array((new Finder)->files()->in(catalogTestRoot('app-modules'))->path('#^[^/]+/src/#')->name('*.php'), false),
        ...iterator_to_array((new Finder)->files()->in(catalogTestRoot('resources/js/lib'))->name(['*.ts', '*.vue'])->notName('*.test.ts'), false),
        new SplFileInfo(catalogTestRoot('resources/js/components/admin/AdminSidebar.vue')),
        ...iterator_to_array((new Finder)->files()->in(catalogTestRoot('vendor/laravel/framework/src/Illuminate/Foundation/Exceptions/views'))->name('*.php'), false),
    ];

    foreach ($sources as $file) {
        // Rejoin a sentence split across lines: 'a '."\n".'. b' and 'a ' + 'b'.
        $text = preg_replace('/([\'"])\s*[.+]\s*\1/', '', (string) file_get_contents($file->getPathname())) ?? '';

        // One line at a time, so a stray apostrophe in a comment or prose
        // cannot pair with a quote further down and invert the file.
        if (preg_match_all('/\'((?:\\\\.|[^\'\\\\\n])*)\'|"((?:\\\\.|[^"\\\\\n])*)"|`((?:\\\\.|[^`\\\\$\n])*)`/', $text, $m)) {
            foreach (array_keys($m[0]) as $i) {
                $literals[stripcslashes($m[1][$i].$m[2][$i].$m[3][$i])] = true;
            }
        }
    }

    // Static (unbound) title/description attributes in any Vue template, and
    // the same pair a page hands its layout in `defineOptions({ layout })`,
    // which AuthLayout (a page's own `title`/`description`) and the settings
    // `Layout.vue` (a breadcrumb's `title`) render through `$t()`. Matched
    // only inside `layout: { … }` itself (M4, #338) — a broader match on the
    // whole `defineOptions({ … })` object would also register a title or
    // description on some unrelated sibling property as if AuthLayout
    // printed it, which it never sees.
    foreach (catalogTestSources()->name('*.vue') as $file) {
        $contents = $file->getContents();
        preg_match_all('/(?<![:\w.-])(?:title|description)="([^"]+)"/', $contents, $attributes);
        preg_match('/defineOptions\(\{.*?\}\);/s', $contents, $options);
        preg_match('/\blayout:\s*\{(.*?)\}\s*,?\s*\}\s*\);/s', $options[0] ?? '', $layoutBlock);
        preg_match_all('/\b(?:title|description):\s*\'((?:\\\\.|[^\'\\\\\n])*)\'/', $layoutBlock[1] ?? '', $layout);

        foreach ([...$attributes[1], ...$layout[1]] as $label) {
            $literals[stripcslashes($label)] = true;
        }
    }

    // AdminSidebar.vue's humanizeModule(): 'game-ops' -> 'Game Ops'.
    foreach (glob(catalogTestRoot('app-modules/*'), GLOB_ONLYDIR) ?: [] as $module) {
        $literals[ucwords(str_replace('-', ' ', basename($module)))] = true;
    }

    // ... and the same for a console entry's own sidebar group (`group: 'theming'`).
    foreach (glob(catalogTestRoot('app-modules/*/src/Providers/*.php')) ?: [] as $provider) {
        preg_match_all("/\\bgroup:\\s*'([a-z-]+)'/", (string) file_get_contents($provider), $groups);

        foreach ($groups[1] as $group) {
            $literals[ucwords(str_replace('-', ' ', $group))] = true;
        }
    }

    return $cache = $literals;
}

it('matches a backtick key with no interpolation, and never one with', function (): void {
    // Inline snippet, not a real source file (M4, #338): exercises
    // `catalogTestKeysInSource()` directly rather than a whole catalog
    // sweep, the same way `TicketLocaleTest` reads a view composer instead
    // of a rendered PDF.
    $keys = catalogTestKeysInSource(<<<'VUE'
        const a = $t(`Save changes`);
        const b = trans(`Discard changes`);
        const name = 'World';
        const c = $t(`Hello ${name}`);
        const d = $t('Quoted still works');
        VUE);

    expect($keys)->toBe([
        'Save changes' => true,
        'Discard changes' => true,
        'Quoted still works' => true,
    ]);
});

it('has a german line for every key the source uses', function (): void {
    $known = array_merge(...array_values(catalogTestCatalogs('de')));
    $missing = array_diff_key(catalogTestUsedKeys(), $known);

    expect(array_keys($missing))->toBe([]);
});

it('keeps no german line the source no longer uses', function (): void {
    $used = catalogTestUsedKeys() + catalogTestSourceLiterals();
    $stale = [];

    foreach (catalogTestCatalogs('de') as $path => $catalog) {
        foreach (array_diff_key($catalog, $used) as $key => $_) {
            $stale[] = "{$path}: {$key}";
        }
    }

    expect($stale)->toBe([]);
});

it('gives one english sentence one german across modules', function (): void {
    $seen = [];
    $conflicts = [];

    foreach (catalogTestCatalogs('de') as $path => $catalog) {
        foreach ($catalog as $key => $value) {
            if (isset($seen[$key]) && $seen[$key][1] !== $value) {
                $conflicts[] = "{$key}: {$seen[$key][0]} says '{$seen[$key][1]}', {$path} says '{$value}'";
            }

            $seen[$key] = [$path, $value];
        }
    }

    expect($conflicts)->toBe([]);
});

/*
| Words German uses as they are. A catalog line whose value equals its key
| passes only when every word in it (placeholders and plural syntax
| stripped) is on a list — "Ticket :reference" and "Teams (:count)" pass,
| "Secret Key" does not. A hyphenated word is one word: "Check-in" matches
| `check-in`, never `check` and `in`. Add a word only when a German reader
| would write it the same way and no German word says it ("Desk" is a
| product term); everything else gets translated.
|
| The lists are module-owned, so two features adding a word never edit the
| same file: `app-modules/<module>/lang/de.as-is.txt` holds the words that
| module's catalog needs, `lang/de.as-is.txt` the root catalog's and the
| ones several modules share. A catalog line is checked against its own
| module's list plus the root list. One lowercase word per line, `#` starts a
| comment. A word its own catalog no longer needs fails the second test
| below, so a list never outlives the line that asked for it.
*/

/** @return list<string> the words in one as-is list; none for a catalog without a file */
function catalogTestAsIsWords(string $path): array
{
    $file = catalogTestRoot($path);

    if (! is_file($file)) {
        return [];
    }

    $words = [];

    foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $word = trim($line);

        if ($word !== '' && ! str_starts_with($word, '#')) {
            $words[] = $word;
        }
    }

    return $words;
}

/** @return list<string> every as-is list that exists, root first */
function catalogTestAsIsLists(): array
{
    return [
        'lang/de.as-is.txt',
        ...array_map(
            static fn (string $file): string => substr($file, strlen(catalogTestRoot()) + 1),
            glob(catalogTestRoot('app-modules/*/lang/de.as-is.txt')) ?: [],
        ),
    ];
}

/** The as-is list that sits beside a catalog: `…/lang/de.json` -> `…/lang/de.as-is.txt`. */
function catalogTestAsIsPath(string $catalogPath): string
{
    return substr($catalogPath, 0, -strlen('.json')).'.as-is.txt';
}

/**
 * The words of a key, the way the as-is lists are read: placeholders and
 * plural syntax stripped, split on anything but letters and hyphens.
 *
 * @return list<string>
 */
function catalogTestWordsOf(string $key): array
{
    $prose = preg_replace(['/:[a-z_]+/i', '/\{\d+\}|\[\d+,(?:\d+|\*)\]/'], ' ', $key) ?? '';

    return array_values(array_filter(array_map(
        static fn (string $word): string => trim($word, '-'),
        preg_split('/[^a-z-]+/i', strtolower($prose)) ?: [],
    )));
}

/**
 * Per German catalog, the words its untranslated lines (value equals key)
 * are made of, with the keys that carry each.
 *
 * @return array<string, array<string, list<string>>> catalog path => word => keys
 */
function catalogTestAsIsNeeds(): array
{
    $needs = [];

    foreach (catalogTestCatalogs('de') as $path => $catalog) {
        foreach ($catalog as $key => $value) {
            if ($value !== $key) {
                continue;
            }

            foreach (catalogTestWordsOf($key) as $word) {
                $needs[$path][$word][] = $key;
            }
        }
    }

    return $needs;
}

it('never ships an english value as a german line', function (): void {
    $shared = catalogTestAsIsWords('lang/de.as-is.txt');
    $untranslated = [];

    foreach (catalogTestAsIsNeeds() as $path => $words) {
        $known = [...$shared, ...catalogTestAsIsWords(catalogTestAsIsPath($path))];

        foreach (array_diff_key($words, array_flip($known)) as $word => $keys) {
            foreach ($keys as $key) {
                $untranslated[] = "{$path}: {$key} — \"{$word}\" is on no as-is list: translate the line, or add the word to ".catalogTestAsIsPath($path).' if German writes it the same way';
            }
        }
    }

    expect($untranslated)->toBe([]);
});

it('keeps no as-is word that no line of its catalog needs', function (): void {
    $needs = catalogTestAsIsNeeds();
    $needed = array_merge(...array_map('array_keys', array_values($needs)));
    $stale = [];

    foreach (catalogTestAsIsLists() as $list) {
        // The root list serves the root catalog and every module that shares
        // a word, so any catalog's line keeps a root word alive; a module's
        // own list only answers for that module's catalog.
        $own = $list === 'lang/de.as-is.txt'
            ? array_flip($needed)
            : ($needs[substr($list, 0, -strlen('.as-is.txt')).'.json'] ?? []);

        foreach (catalogTestAsIsWords($list) as $word) {
            if (! array_key_exists($word, $own)) {
                $stale[] = "{$list}: {$word}";
            }
        }
    }

    expect($stale)->toBe([]);
});

it('keeps each as-is list to lowercase words, once each', function (): void {
    $offenders = [];

    foreach (catalogTestAsIsLists() as $list) {
        $words = catalogTestAsIsWords($list);

        foreach ($words as $word) {
            if (preg_match('/^[a-z]+(?:-[a-z]+)*$/', $word) !== 1) {
                $offenders[] = "{$list}: {$word} is not one lowercase word";
            }
        }

        foreach (array_keys(array_filter(array_count_values($words), static fn (int $n): bool => $n > 1)) as $word) {
            $offenders[] = "{$list}: {$word} is listed twice";
        }
    }

    expect($offenders)->toBe([]);
});

// An ADR number is an internal architecture record, not something a person
// using the product can look up. Comments, docblocks and test names may cite
// one; a catalog key or line is text somebody reads.
it('never names an ADR in a translation key or line', function (): void {
    $offenders = [];

    foreach (['de', 'en'] as $locale) {
        foreach (catalogTestCatalogs($locale) as $path => $catalog) {
            foreach ($catalog as $key => $value) {
                if (preg_match('/\bADR-?\d+/i', (string) $key) === 1 || preg_match('/\bADR-?\d+/i', (string) $value) === 1) {
                    $offenders[] = "{$path}: {$key}";
                }
            }
        }
    }

    expect($offenders)->toBe([]);
});
