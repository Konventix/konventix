/*
  Konventix's own ESLint rules, kept out of eslint.config.js so Vitest can
  test them (resources/js/lib/konventixEslintPlugin.test.ts) and the config
  stays a list of what applies where.
*/

/*
  ---------------------------------------------------------------------------
  ADR-0074: the shared primitives take shape from their element group.
  ---------------------------------------------------------------------------
  Buttons, inputs, cards, dialogs and the rest of the migrated shadcn-vue
  primitives draw corners, borders and shadows only through their group's
  tokens — `rounded-controls`, `edge-surfaces`, `shadow-overlays-menu`, … —
  so a theme can change them. A raw `rounded-md`, `border`, `border-b`,
  `border-dashed` or `shadow-sm` there is a corner a theme cannot reach.
  Border *colour* utilities (`border-input`, `border-transparent`) and the
  `border-0` reset stay allowed; a selector string such as `[.border-b]` is
  not a utility and is skipped.
*/
const shapeCandidate = /(?<![\w.[-])(?:rounded|shadow|border)(?:-[^\s'"`]*)?/g;

// Only the utilities ADR-0074 defines: a typo such as `shadow-overlays-md`
// generates no CSS under any theme, so it counts as raw too.
const groupShapeToken =
    /^(?:rounded-(?:controls(?:-inner|-pill)?|surfaces(?:-panel)?|overlays(?:-menu|-item|-xs|-arrow)?)|shadow-(?:controls|surfaces|overlays(?:-menu)?))$/;

const borderWidthOrStyle =
    /^border(?:-(?:[xytblrse](?:-(?:\d+|\[[^\]]*\]))?|\d+|\[[^\]]*\]|solid|dashed|dotted|double|hidden|none))?$/;

/**
 * Every raw shape utility in a source text, with its offset.
 *
 * @param {string} text
 * @returns {Array<{ index: number, match: string }>}
 */
export function findRawShapeUtilities(text) {
    /** @type {Array<{ index: number, match: string }>} */
    const found = [];

    shapeCandidate.lastIndex = 0;

    let match = shapeCandidate.exec(text);

    while (match !== null) {
        const token = match[0];
        const isRaw = token.startsWith('border')
            ? borderWidthOrStyle.test(token) && token !== 'border-0'
            : !groupShapeToken.test(token);

        if (isRaw) {
            found.push({ index: match.index, match: token });
        }

        match = shapeCandidate.exec(text);
    }

    return found;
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

export const konventixPlugin = {
    rules: {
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
                        'Disallow raw radius, border-width/style and shadow utilities in the themed primitives in favour of their element group tokens (ADR-0074).',
                },
                schema: [],
                messages: {
                    rawShapeUtility:
                        'Shape utility `{{ match }}` is hard-coded (ADR-0074). Use the element group token, e.g. `rounded-controls`, `edge-surfaces` or `shadow-overlays`.',
                },
            },
            create(context) {
                const sourceCode =
                    context.sourceCode ?? context.getSourceCode();

                return {
                    Program() {
                        for (const { index, match } of findRawShapeUtilities(
                            sourceCode.text,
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
