/*
  Konventix's own ESLint rules, kept out of eslint.config.js so Vitest can
  test them (resources/js/lib/konventixEslintPlugin.test.ts) and the config
  stays a list of what applies where.
*/

/*
  ---------------------------------------------------------------------------
  ADR-0074: corners, borders and shadows come from the element groups.
  ---------------------------------------------------------------------------
  The themed primitives (strict) and every Vue file a brand page draws
  (plan slice 5b, with BRAND_SHAPE_OPTIONS) take radius, border and shadow
  only from their group's tokens — `rounded-controls`, `edge-surfaces`,
  `shadow-overlays-menu`, … — so a theme can change them. A raw
  `rounded-md`, `border`, `border-dashed` or `shadow-sm` is a corner a
  theme cannot reach. Border *colour* utilities (`border-input`,
  `border-controls-flat`) and the `border-0` reset stay allowed; a selector
  string such as `[.border-b]` is not a utility and is skipped.

  Only class text is read: comments, `<style>` blocks and the strings
  handed to the translator are blanked first (offsets kept), and a region
  between `<!-- eslint-disable konventix/no-raw-shape-utilities -->` and
  its `eslint-enable` is skipped here exactly as ESLint skips it — so the
  Vitest pins and `npm run lint` agree.
*/
const shapeCandidate =
    /(?<![\w.[-])(?:rounded|shadow|border)(?:-[^\s'"`]*)?(?!\w)/g;

// Only the utilities ADR-0074 defines: a typo such as `shadow-overlays-md`
// generates no CSS under any theme, so it counts as raw too. A side prefix
// (`rounded-t-surfaces-hero`, `rounded-r-controls`) takes the same steps.
const groupShapeToken =
    /^(?:rounded-(?:(?:[setrbl]|ss|se|es|ee|tl|tr|br|bl)-)?(?:controls(?:-inner|-pill|-xs|-sm|-lg)?|surfaces(?:-panel|-inset|-hero)?|overlays(?:-menu|-item|-xs|-arrow)?)|shadow-(?:controls(?:-flat)?|surfaces(?:-flat)?|overlays(?:-menu|-flyout)?))$/;

const borderWidthOrStyle =
    /^border(?:-(?:[xytblrse](?:-(?:\d+|\[[^\]]*\]))?|\d+|\[[^\]]*\]|solid|dashed|dotted|double|hidden|none))?$/;

/** A one-sided border: a divider between rows or an accent rule, not an element's edge. */
const sideBorder = /^border-[xytblrse](?:-(?:\d+|\[[^\]]*\]))?$/;

/**
 * Horizontal padding of 2 or more — `px-3`, `sm:px-3`, one side's `pr-3`,
 * `ps-2` — makes the `rounded-full` carrying it a pill-shaped control, not
 * a circle. A variant prefix counts (the pill exists at that width).
 */
const pillPadding = /(?<![\w-])p[xlrse]-(?:[2-9]|1\d)(?:\.5)?(?![\w.])/;

const unscanned = [
    /<!--\s*eslint-disable\s+konventix\/no-raw-shape-utilities\s*-->[\s\S]*?<!--\s*eslint-enable\s+konventix\/no-raw-shape-utilities\s*-->/g,
    /<style\b[\s\S]*?<\/style>/g,
    /<!--[\s\S]*?-->/g,
    /\/\*[\s\S]*?\*\//g,
    /(?<![^\s])\/\/[^\n]*/g,
    /(?<![\w.$])(?:\$t|\$tChoice|trans|transChoice|wTrans)\(\s*(['"`])(?:\\.|(?!\1)[^\\])*\1/g,
];

const quotes = '\'"`';

/**
 * The text with everything that is not class text blanked out — line
 * breaks and offsets kept, so a report still points at the right column.
 *
 * @param {string} text
 * @returns {string}
 */
export function maskUnscanned(text) {
    return unscanned.reduce(
        (masked, pattern) =>
            masked.replace(pattern, (part) => part.replace(/[^\n]/g, ' ')),
        text,
    );
}

/**
 * The quoted class string around an offset.
 *
 * @param {string} text
 * @param {number} index
 * @returns {string}
 */
function classStringAround(text, index) {
    let start = index;

    while (start > 0 && !quotes.includes(text[start - 1])) {
        start--;
    }

    let end = index;

    while (end < text.length && !quotes.includes(text[end])) {
        end++;
    }

    return text.slice(start, end);
}

/**
 * The options for every Vue file a brand page draws (plan slice 5b,
 * "Resolved" 25): a circle — `rounded-full` without horizontal padding:
 * avatars, dots, counters — and a one-sided border — dividers, accent
 * rules — are shapes of their own, not a group's corner or edge.
 */
export const BRAND_SHAPE_OPTIONS = { circles: true, sides: true };

/**
 * Every raw shape utility in a source text, with its offset.
 *
 * @param {string} text
 * @param {{ circles?: boolean, sides?: boolean }} [options]
 * @returns {Array<{ index: number, match: string }>}
 */
export function findRawShapeUtilities(
    text,
    { circles = false, sides = false } = {},
) {
    /** @type {Array<{ index: number, match: string }>} */
    const found = [];
    const scanned = maskUnscanned(text);

    shapeCandidate.lastIndex = 0;

    let match = shapeCandidate.exec(scanned);

    while (match !== null) {
        const token = match[0];
        const isCircle =
            circles &&
            token === 'rounded-full' &&
            !pillPadding.test(classStringAround(scanned, match.index));
        const isRaw = token.startsWith('border')
            ? borderWidthOrStyle.test(token) &&
              token !== 'border-0' &&
              !(sides && sideBorder.test(token))
            : !groupShapeToken.test(token) && !isCircle;

        if (isRaw) {
            found.push({ index: match.index, match: token });
        }

        match = shapeCandidate.exec(scanned);
    }

    return found;
}

/** A solid status or accent fill on the element itself (no variant, no opacity). */
const filledBackground =
    /(?<![\w:/-])bg-(?:accent|primary|danger|success|warning)(?![\w/-])/;

/** The text colour that sits on such a fill. */
const filledText =
    /(?<![\w:/-])text-(?:on-accent|(?:accent|primary|danger|success|warning)-contrast)(?![\w-])/;

/** Any controls radius except the inner one (a nested element, not the control's own edge). */
const controlsRadius =
    /(?<![\w:-])rounded-controls(?:-pill|-xs|-sm|-lg)?(?![\w-])/;

/**
 * Class strings that paint a filled control — a solid accent or status
 * background with its contrast text and a controls radius — but miss the
 * flat edge or shadow, so a theme's border and hard shadow would not reach
 * them (plan "Resolved" 22). Raw-utility linting cannot see a *missing*
 * utility, so this is the second half of the guard.
 *
 * @param {string} text
 * @returns {string[]}
 */
export function findUnthemedFilledControls(text) {
    return [...maskUnscanned(text).matchAll(/\bclass="([^"]*)"|'([^'\n]*)'/g)]
        .map((match) => match[1] ?? match[2])
        .filter(
            (classes) =>
                filledBackground.test(classes) &&
                filledText.test(classes) &&
                controlsRadius.test(classes),
        )
        .filter(
            (classes) =>
                !/(?<![\w:-])edge-controls-flat(?![\w-])/.test(classes) ||
                !/(?<![\w:-])shadow-controls-flat(?![\w-])/.test(classes),
        );
}

/*
  ---------------------------------------------------------------------------
  ADR-0008: components reference semantic design tokens, never palette values.
  ---------------------------------------------------------------------------
  The rule below is the guard the ADR asks for. It scans the raw source text of
  every frontend file, so it catches violations wherever classes are written:
  static `class="..."` attributes, `:class` expressions, `cn(...)` / `cva(...)`
  argument strings in .ts, and plain string literals.

  Add a token to both layers of resources/css/app.css instead of reaching for a
  palette utility.
*/
const tailwindPaletteFamilies = [
    'slate',
    'gray',
    'zinc',
    'neutral',
    'stone',
    'red',
    'orange',
    'amber',
    'yellow',
    'lime',
    'green',
    'emerald',
    'teal',
    'cyan',
    'sky',
    'blue',
    'indigo',
    'violet',
    'purple',
    'fuchsia',
    'pink',
    'rose',
].join('|');

/** Utility namespaces that take a color; `bg-`, `border-t-`, `ring-offset-`, … */
const colorUtilityPrefixes = [
    'bg',
    'text',
    'border',
    'divide',
    'outline',
    'ring',
    'inset-ring',
    'shadow',
    'inset-shadow',
    'from',
    'via',
    'to',
    'fill',
    'stroke',
    'accent',
    'caret',
    'decoration',
    'placeholder',
    'selection',
].join('|');

/** Any variant chain may precede the utility, e.g. `dark:hover:bg-zinc-800`. */
const utilityHead = `(?<![\\w-])(?:${colorUtilityPrefixes})(?:-[a-z]{1,12})*-`;

const colorFunctions = 'rgba?|hsla?|hwb|lab|lch|oklab|oklch|color-mix|color';

/**
 * @type {Array<[string, RegExp]>}
 */
const forbiddenColorPatterns = [
    [
        'paletteUtility',
        new RegExp(
            `${utilityHead}(?:(?:${tailwindPaletteFamilies})-(?:50|\\d{2,3})|white|black)(?![\\w-])`,
            'g',
        ),
    ],
    [
        'arbitraryColor',
        new RegExp(
            `${utilityHead}\\[(?:[a-z-]+:)?\\s*(?:#[0-9a-fA-F]{3,8}|(?:${colorFunctions})\\()`,
            'g',
        ),
    ],
    [
        'rawColor',
        new RegExp(
            `(?<![\\w-])(?:#[0-9a-fA-F]{6}(?:[0-9a-fA-F]{2})?(?![\\w-])|(?:${colorFunctions})\\()`,
            'g',
        ),
    ],
];

/**
 * #402: `<Link><Button>` nests a button inside an anchor: invalid HTML,
 * two tab stops, and the button's own cursor/hover fight the link's. The
 * catalogue way is `<Button as-child><Link>`.
 */
const linkWrappingButton = /<(Link|a)\b[^>]*>\s*<Button\b/g;

/**
 * @param {string} text
 * @returns {{ index: number, match: string }[]}
 */
export function findLinkWrappingButton(text) {
    return [...text.matchAll(linkWrappingButton)].map((hit) => ({
        index: hit.index,
        match: hit[0],
    }));
}

/**
 * ADR-0075: a list is `@/components/ui/table`, never a hand-drawn
 * `<table>`. Text and the `Table*` components do not match.
 *
 * @param {string} text
 * @returns {{ index: number, match: string }[]}
 */
export function findRawTables(text) {
    return [...maskComments(text).matchAll(/<table\b/g)].map((hit) => ({
        index: hit.index,
        match: hit[0],
    }));
}

/**
 * ADR-0075: a column cell that renders its own link (`cell: (…) => h(Link`)
 * instead of `col.primary` / `col.link`. Only the arrow's direct return
 * counts, so `col.*` usage and a later `h(Link` in another column never match.
 *
 * @param {string} text
 * @returns {{ index: number, match: string }[]}
 */
export function findLinkCellRenderers(text) {
    return [
        ...text.matchAll(
            /\bcell\s*:\s*(?:\([^()]*\)|\(\{[^{}]*\}\)|\w+)\s*=>\s*h\(\s*(?:Link|'a'|"a")\b/g,
        ),
    ].map((hit) => ({ index: hit.index, match: hit[0] }));
}

/** Comments blanked, offsets kept. */
function maskComments(text) {
    return text
        .replace(/<!--[\s\S]*?-->|\/\*[\s\S]*?\*\//g, (part) =>
            part.replace(/[^\n]/g, ' '),
        )
        .replace(/(?<![^\s;{}(,])\/\/[^\n]*/g, (part) =>
            part.replace(/[^\n]/g, ' '),
        );
}

/**
 * ADR-0075: confirmations go through `useConfirm()`. A call to the global
 * `confirm(` / `window.confirm(` is flagged; a declaration (`function
 * confirm`, a method `confirm(x) {`), a member (`queue.confirm(`) and an
 * object key (`confirm:`) are not.
 *
 * @param {string} text
 * @returns {{ index: number, match: string }[]}
 */
export function findWindowConfirm(text) {
    const masked = maskComments(text);

    return [...masked.matchAll(/(?<![\w.$])(?:window\.)?confirm\(/g)]
        .filter((hit) => {
            const before = masked.slice(Math.max(0, hit.index - 12), hit.index);
            const after = masked.slice(hit.index + hit[0].length);

            return (
                !/(?:function|async|get|set)\s+$/.test(before) &&
                !(
                    hit[0] === 'confirm(' &&
                    /^[^()]*\)\s*(?::[^{;=]*)?\{/.test(after) &&
                    !/(?:if|while|&&|\|\||!|\()\s*$/.test(before)
                )
            );
        })
        .map((hit) => ({ index: hit.index, match: hit[0] }));
}

export const konventixPlugin = {
    rules: {
        'no-raw-table': {
            meta: {
                type: 'problem',
                docs: {
                    description:
                        'Disallow a hand-drawn table element; use @/components/ui/table (ADR-0075).',
                },
                schema: [],
                messages: {
                    found: 'Use the table components from @/components/ui/table instead of a raw <table> (ADR-0075).',
                },
            },
            create(context) {
                const sourceCode =
                    context.sourceCode ?? context.getSourceCode();

                return {
                    Program() {
                        for (const hit of findRawTables(sourceCode.text)) {
                            context.report({
                                loc: {
                                    start: sourceCode.getLocFromIndex(
                                        hit.index,
                                    ),
                                    end: sourceCode.getLocFromIndex(
                                        hit.index + hit.match.length,
                                    ),
                                },
                                messageId: 'found',
                            });
                        }
                    },
                };
            },
        },
        'no-hand-rolled-cell-links': {
            meta: {
                type: 'problem',
                docs: {
                    description:
                        'Disallow cells that render their own link; use col.primary or col.link (ADR-0075).',
                },
                schema: [],
                messages: {
                    found: 'Use col.primary / col.link (or TableLink) instead of a hand-made link cell (ADR-0075).',
                },
            },
            create(context) {
                const sourceCode =
                    context.sourceCode ?? context.getSourceCode();

                return {
                    Program() {
                        for (const hit of findLinkCellRenderers(
                            sourceCode.text,
                        )) {
                            context.report({
                                loc: {
                                    start: sourceCode.getLocFromIndex(
                                        hit.index,
                                    ),
                                    end: sourceCode.getLocFromIndex(
                                        hit.index + hit.match.length,
                                    ),
                                },
                                messageId: 'found',
                            });
                        }
                    },
                };
            },
        },
        'no-window-confirm': {
            meta: {
                type: 'problem',
                docs: {
                    description:
                        'Disallow window.confirm; use useConfirm() (ADR-0075).',
                },
                schema: [],
                messages: {
                    found: 'Use useConfirm() instead of window.confirm() (ADR-0075).',
                },
            },
            create(context) {
                const sourceCode =
                    context.sourceCode ?? context.getSourceCode();

                return {
                    Program() {
                        for (const hit of findWindowConfirm(sourceCode.text)) {
                            context.report({
                                loc: {
                                    start: sourceCode.getLocFromIndex(
                                        hit.index,
                                    ),
                                    end: sourceCode.getLocFromIndex(
                                        hit.index + hit.match.length,
                                    ),
                                },
                                messageId: 'found',
                            });
                        }
                    },
                };
            },
        },
        'no-link-wrapping-button': {
            meta: {
                type: 'problem',
                docs: {
                    description:
                        'Disallow a Link or anchor whose first child is a Button; use <Button as-child><Link> (#402).',
                },
                schema: [],
                messages: {
                    linkWrapsButton:
                        'Use <Button as-child><Link> instead of a Link wrapping a Button (#402).',
                },
            },
            create(context) {
                const sourceCode =
                    context.sourceCode ?? context.getSourceCode();

                return {
                    Program() {
                        for (const hit of findLinkWrappingButton(
                            sourceCode.text,
                        )) {
                            context.report({
                                loc: {
                                    start: sourceCode.getLocFromIndex(
                                        hit.index,
                                    ),
                                    end: sourceCode.getLocFromIndex(
                                        hit.index + hit.match.length,
                                    ),
                                },
                                messageId: 'linkWrapsButton',
                            });
                        }
                    },
                };
            },
        },
        'no-palette-colors': {
            meta: {
                type: 'problem',
                docs: {
                    description:
                        'Disallow Tailwind palette utilities and arbitrary color values in favour of the semantic design tokens defined in resources/css/app.css (ADR-0008).',
                },
                schema: [],
                messages: {
                    paletteUtility:
                        'Palette utility `{{ match }}` is forbidden (ADR-0008). Use a semantic token utility such as `bg-surface`, `text-text-muted` or `bg-accent`.',
                    arbitraryColor:
                        'Arbitrary color value `{{ match }}…` is forbidden (ADR-0008). Add a token to resources/css/app.css and use it instead.',
                    rawColor:
                        'Raw color literal `{{ match }}` is forbidden (ADR-0008). Reference a design token, e.g. `var(--accent)`.',
                },
            },
            create(context) {
                const sourceCode =
                    context.sourceCode ?? context.getSourceCode();

                return {
                    Program() {
                        const text = sourceCode.text;

                        for (const [
                            messageId,
                            pattern,
                        ] of forbiddenColorPatterns) {
                            pattern.lastIndex = 0;

                            let match = pattern.exec(text);

                            while (match !== null) {
                                context.report({
                                    loc: {
                                        start: sourceCode.getLocFromIndex(
                                            match.index,
                                        ),
                                        end: sourceCode.getLocFromIndex(
                                            match.index + match[0].length,
                                        ),
                                    },
                                    messageId,
                                    data: { match: match[0] },
                                });

                                match = pattern.exec(text);
                            }
                        }
                    },
                };
            },
        },
        'no-raw-shape-utilities': {
            meta: {
                type: 'problem',
                docs: {
                    description:
                        'Disallow raw radius, border-width/style and shadow utilities in the themed primitives and on brand pages in favour of their element group tokens (ADR-0074).',
                },
                schema: [
                    {
                        type: 'object',
                        properties: {
                            circles: { type: 'boolean' },
                            sides: { type: 'boolean' },
                        },
                        additionalProperties: false,
                    },
                ],
                messages: {
                    rawShapeUtility:
                        'Shape utility `{{ match }}` is hard-coded (ADR-0074). Use the element group token, e.g. `rounded-controls`, `edge-surfaces` or `shadow-overlays`; a pill-shaped control is `rounded-controls-pill`.',
                },
            },
            create(context) {
                const sourceCode =
                    context.sourceCode ?? context.getSourceCode();

                return {
                    Program() {
                        for (const { index, match } of findRawShapeUtilities(
                            sourceCode.text,
                            context.options[0] ?? {},
                        )) {
                            context.report({
                                loc: {
                                    start: sourceCode.getLocFromIndex(index),
                                    end: sourceCode.getLocFromIndex(
                                        index + match.length,
                                    ),
                                },
                                messageId: 'rawShapeUtility',
                                data: { match },
                            });
                        }
                    },
                };
            },
        },
    },
};
