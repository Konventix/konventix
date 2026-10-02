import { describe, expect, it } from 'vitest';
import {
    BRAND_SHAPE_OPTIONS,
    findLinkCellRenderers,
    findLinkWrappingButton,
    findRawShapeUtilities,
    findRawTables,
    findUnthemedFilledControls,
    findWindowConfirm,
    konventixPlugin,
} from '../../../contrib/eslint/konventix-plugin.js';

/**
 * D-THM-11: the themed primitives draw shape only through their group
 * tokens. The rule reads raw source text like the palette rule does; the
 * last test runs it over the migrated files themselves, so a regression
 * fails here as well as in `npm run lint`.
 */
const guarded = import.meta.glob<string>(
    '/resources/js/components/ui/{alert,badge,button,card,checkbox,combobox,dialog,dropdown-menu,input,navigation-menu,select,sheet,sonner,textarea,tooltip}/*.{vue,ts}',
    { query: '?raw', import: 'default', eager: true },
);

describe('findRawShapeUtilities', () => {
    it('flags raw radius, border width and style, and shadow utilities, variants included', () => {
        const text =
            "'rounded-md border shadow-xs sm:rounded-lg border-b border-2 border-dashed rounded-[4px] shadow'";

        expect(findRawShapeUtilities(text).map((hit) => hit.match)).toEqual([
            'rounded-md',
            'border',
            'shadow-xs',
            'rounded-lg',
            'border-b',
            'border-2',
            'border-dashed',
            'rounded-[4px]',
            'shadow',
        ]);
    });

    it('flags any numeric or arbitrary border width, and unknown group suffixes', () => {
        const text =
            "'border-1 border-3 border-t-1 border-x-[3px] border-t-[3px] shadow-overlays-md rounded-overlays-xyz rounded-controls-menu shadow-controls-menu'";

        expect(findRawShapeUtilities(text).map((hit) => hit.match)).toEqual([
            'border-1',
            'border-3',
            'border-t-1',
            'border-x-[3px]',
            'border-t-[3px]',
            'shadow-overlays-md',
            'rounded-overlays-xyz',
            'rounded-controls-menu',
            'shadow-controls-menu',
        ]);
    });

    it('accepts every group utility the contract defines', () => {
        const text =
            "'rounded-controls rounded-controls-inner rounded-controls-pill rounded-surfaces rounded-surfaces-panel rounded-overlays rounded-overlays-menu rounded-overlays-item rounded-overlays-xs rounded-overlays-arrow shadow-controls shadow-surfaces shadow-overlays shadow-overlays-menu file:border-0'";

        expect(findRawShapeUtilities(text)).toEqual([]);
    });

    it('lets group tokens, border colours, the border reset and selector strings through', () => {
        const text =
            "'rounded-controls edge-surfaces shadow-overlays-menu sm:rounded-overlays border-input border-transparent focus-visible:border-ring aria-invalid:border-destructive border-border file:border-0 [.border-b]:pb-6 transition-[color,box-shadow]'";

        expect(findRawShapeUtilities(text)).toEqual([]);
    });

    it('keeps every migrated primitive on group tokens', () => {
        expect(Object.keys(guarded).length).toBeGreaterThan(20);

        for (const [file, source] of Object.entries(guarded)) {
            expect(findRawShapeUtilities(source), file).toEqual([]);
        }
    });

    it('registers the rule beside the palette rule', () => {
        expect(Object.keys(konventixPlugin.rules).sort()).toEqual([
            'no-hand-rolled-cell-links',
            'no-link-wrapping-button',
            'no-palette-colors',
            'no-raw-shape-utilities',
            'no-raw-table',
            'no-window-confirm',
        ]);
    });
});

/**
 * Plan slice 5b ("Resolved" 25, 26): brand pages keep circles and
 * one-sided dividers, and the guard reads class text only — not comments,
 * style blocks, translated strings or words that merely start like a
 * utility — so it can run over every brand-facing Vue file.
 */
describe('findRawShapeUtilities on brand pages', () => {
    it('lets circles and one-sided borders through with the brand options, nothing else', () => {
        const text =
            "'size-2 rounded-full border-b border-t-2 last:border-b-0 border-l-4 rounded-md border'";

        expect(findRawShapeUtilities(text).map((hit) => hit.match)).toEqual([
            'rounded-full',
            'border-b',
            'border-t-2',
            'border-b-0',
            'border-l-4',
            'rounded-md',
            'border',
        ]);
        expect(
            findRawShapeUtilities(text, BRAND_SHAPE_OPTIONS).map(
                (hit) => hit.match,
            ),
        ).toEqual(['rounded-md', 'border']);
    });

    it('calls a rounded-full with horizontal padding a pill-shaped control', () => {
        const text =
            'class="rounded-full bg-success/15 px-2 py-0.5" class="size-2 rounded-full" class="rounded-full bg-accent px-1"';

        expect(findRawShapeUtilities(text, BRAND_SHAPE_OPTIONS)).toEqual([
            { index: text.indexOf('rounded-full'), match: 'rounded-full' },
        ]);
    });

    it('also calls variant-prefixed or one-sided padding a pill', () => {
        for (const padding of ['sm:px-3', 'pr-3 pl-1', 'ps-2', 'md:pl-4']) {
            const text = `class="rounded-full bg-accent ${padding}"`;

            expect(
                findRawShapeUtilities(text, BRAND_SHAPE_OPTIONS),
                padding,
            ).toHaveLength(1);
        }

        expect(
            findRawShapeUtilities(
                'class="rounded-full pl-1 pr-1 sm:px-1"',
                BRAND_SHAPE_OPTIONS,
            ),
        ).toEqual([]);
    });

    it('finds a filled control without the flat edge or shadow', () => {
        const bad = [
            "'rounded-controls-pill bg-accent text-on-accent'",
            "'rounded-controls-sm bg-danger text-danger-contrast shadow-controls-flat'",
            "'rounded-controls bg-success px-2 text-success-contrast edge-controls-flat'",
        ].join(' ');

        expect(findUnthemedFilledControls(bad)).toHaveLength(3);
        expect(
            findUnthemedFilledControls(
                "'rounded-controls-pill bg-accent text-on-accent edge-controls-flat shadow-controls-flat' 'rounded-full bg-accent px-1 text-on-accent' 'rounded-controls bg-accent/10 text-accent' 'rounded-controls-inner bg-accent text-on-accent'",
            ),
        ).toEqual([]);
    });

    it('accepts the slice-5b steps, side radii and flat utilities', () => {
        const text =
            "'rounded-controls-xs rounded-controls-sm rounded-controls-lg rounded-surfaces-inset rounded-surfaces-hero rounded-t-surfaces-hero rounded-r-controls rounded-tl-overlays-item shadow-controls-flat shadow-surfaces-flat shadow-overlays-flyout edge-controls-flat border-controls-flat edge-surfaces-dashed'";

        expect(findRawShapeUtilities(text)).toEqual([]);
    });

    it('reads neither comments, style blocks, translated strings nor words that start like a utility', () => {
        const text = [
            '<!-- a rounded border -->',
            '/* shadow-sm */',
            '// rounded up to the next batch',
            '<style scoped>table { border: 1px solid var(--border); }</style>',
            "{{ $t('No shadow') }} {{ trans('Hard shadow') }} bordered {{ shadowLabel(option.preview.shadow) }}",
        ].join('\n');

        expect(findRawShapeUtilities(text, BRAND_SHAPE_OPTIONS)).toEqual([]);
    });

    it('skips an exempted region, at the offsets of the original text', () => {
        const text = [
            '<!-- eslint-disable konventix/no-raw-shape-utilities -->',
            '<Avatar class="size-24 border-4 border-surface">',
            '</Avatar>',
            '<!-- eslint-enable konventix/no-raw-shape-utilities -->',
            '<div class="rounded-md">',
        ].join('\n');

        expect(findRawShapeUtilities(text, BRAND_SHAPE_OPTIONS)).toEqual([
            { index: text.indexOf('rounded-md'), match: 'rounded-md' },
        ]);
    });

    it('takes the brand options as its one rule option', () => {
        expect(
            konventixPlugin.rules['no-raw-shape-utilities'].meta.schema,
        ).toHaveLength(1);
        expect(BRAND_SHAPE_OPTIONS).toEqual({ circles: true, sides: true });
    });
});

describe('findRawShapeUtilities masking leaves real classes visible', () => {
    const hits = (text: string) =>
        findRawShapeUtilities(text, BRAND_SHAPE_OPTIONS).map(
            (hit) => hit.match,
        );

    it('still reports beside a URL attribute', () => {
        expect(
            hits('<a href="https://example.com//path" class="rounded-md">'),
        ).toEqual(['rounded-md']);
    });

    it('still reports on the same line as a translator call', () => {
        expect(hits('{{ $t(\'Save\') }} <b class="shadow-sm">')).toEqual([
            'shadow-sm',
        ]);
        expect(hits('{{ $tChoice(\'Items\', 2) }} <b class="border">')).toEqual(
            ['border'],
        );
        expect(hits('{{ wTrans(\'Save\') }} <b class="rounded-lg">')).toEqual([
            'rounded-lg',
        ]);
    });

    it('still reports in a :class binding', () => {
        expect(
            hits(`<div :class="{ 'rounded-md': active, 'p-2': !active }">`),
        ).toEqual(['rounded-md']);
    });

    it('still reports in a cva variants string', () => {
        expect(
            hits(`const v = cva('inline-flex rounded-md', { variants: {} });`),
        ).toEqual(['rounded-md']);
    });

    it('does not let a text node starting with // swallow the markup after it', () => {
        expect(hits('<p>//text</p><div class="rounded-md">')).toEqual([
            'rounded-md',
        ]);
    });

    it('still masks a // comment on its own line', () => {
        expect(hits('  // rounded-md is raw\n<div class="shadow-sm">')).toEqual(
            ['shadow-sm'],
        );
    });
});

describe('findLinkWrappingButton', () => {
    it('flags a Link whose first child is a Button', () => {
        const text = `<Link :href="x">\n    <Button variant="outline" size="sm">Edit</Button>\n</Link>`;
        expect(findLinkWrappingButton(text)).toHaveLength(1);
    });

    it('accepts Button as-child around a Link', () => {
        const text = `<Button as-child variant="secondary"><Link :href="x">Hub</Link></Button>`;
        expect(findLinkWrappingButton(text)).toEqual([]);
    });

    it('accepts text links and anchors around icons', () => {
        expect(
            findLinkWrappingButton(
                `<Link :href="x"><Pencil class="size-4" /></Link>`,
            ),
        ).toEqual([]);
    });
});

describe('findRawTables', () => {
    it('flags a table element', () => {
        expect(
            findRawTables(
                '<template><table class="w-full"></table></template>',
            ),
        ).toHaveLength(1);
    });

    it('ignores the word in text and Table components', () => {
        expect(
            findRawTables(
                '<Table sticky-first><TableRow /></Table> a table of contents',
            ),
        ).toEqual([]);
    });
});

describe('findLinkCellRenderers', () => {
    it('flags h(Link inside a column cell', () => {
        expect(
            findLinkCellRenderers(
                'cell: ({ row }) => h(Link, { href: x }, () => row.original.name)',
            ),
        ).toHaveLength(1);
    });

    it('accepts col helpers', () => {
        expect(
            findLinkCellRenderers(
                "col.primary('name', { label: 'Name', href: (r) => x })",
            ),
        ).toEqual([]);
    });

    it('does not reach across columns to a later h(Link', () => {
        expect(
            findLinkCellRenderers(
                "{ cell: ({ row }) => row.original.name },\n{ id: 'x', header: () => h(Link, {}) }",
            ),
        ).toEqual([]);
    });
});

describe('findWindowConfirm', () => {
    it('flags window.confirm and bare confirm calls', () => {
        expect(findWindowConfirm('if (!confirm(trans("x"))) {}')).toHaveLength(
            1,
        );
        expect(findWindowConfirm('window.confirm("x")')).toHaveLength(1);
    });

    it('accepts useConfirm and ask', () => {
        expect(
            findWindowConfirm('const ask = useConfirm(); await ask({})'),
        ).toEqual([]);
        expect(
            findWindowConfirm('confirmQueue.settle(true); props.confirm'),
        ).toEqual([]);
    });

    it('accepts declarations, methods, members and keys named confirm', () => {
        expect(findWindowConfirm('function confirm(x) { return x; }')).toEqual(
            [],
        );
        expect(
            findWindowConfirm('const o = { confirm(x) { emit(x); } };'),
        ).toEqual([]);
        expect(
            findWindowConfirm('async confirm(x: string): Promise<void> {}'),
        ).toEqual([]);
        expect(
            findWindowConfirm('queue.confirm(x); const o = { confirm: 1 };'),
        ).toEqual([]);
    });

    it('ignores comments', () => {
        expect(findWindowConfirm('// confirm(x)\n/* confirm(y) */')).toEqual(
            [],
        );
    });
});

describe('table guard over the real sources', () => {
    const sources = import.meta.glob<string>(
        ['/resources/js/**/*.vue', '/app-modules/*/resources/js/**/*.vue'],
        { query: '?raw', import: 'default', eager: true },
    );
    // The catalogue draws tables; these three are grids, not lists (ADR-0075).
    const allowed = [
        '/resources/js/components/ui/table/',
        '/app-modules/competition/resources/js/components/bracket/BracketTable.vue',
        '/app-modules/agenda/resources/js/components/ProgrammeGrid.vue',
        '/app-modules/competition/resources/js/components/admin/board/PlanTab.vue',
    ];

    it('finds no raw table outside the catalogue and the named grids', () => {
        const offenders = Object.entries(sources)
            .filter(
                ([path]) => !allowed.some((prefix) => path.startsWith(prefix)),
            )
            .filter(([, text]) => findRawTables(text).length > 0)
            .map(([path]) => path);

        expect(offenders).toEqual([]);
    });
});
