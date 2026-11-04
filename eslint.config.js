import stylistic from '@stylistic/eslint-plugin';
import {
    defineConfigWithVueTs,
    vueTsConfigs,
} from '@vue/eslint-config-typescript';
import prettier from 'eslint-config-prettier/flat';
import importPlugin from 'eslint-plugin-import';
import vue from 'eslint-plugin-vue';
import {
    brandShapeGuardFiles,
    brandShapeGuardIgnores,
} from './contrib/eslint/brand-shape-scope.js';
import {
    BRAND_SHAPE_OPTIONS,
    konventixPlugin,
} from './contrib/eslint/konventix-plugin.js';

/*
  ADR-0008's palette guard and ADR-0074's shape guard live in
  contrib/eslint/konventix-plugin.js, where Vitest can test them.
*/

const controlStatements = [
    'if',
    'return',
    'for',
    'while',
    'do',
    'switch',
    'try',
    'throw',
];
const paddingAroundControl = [
    ...controlStatements.flatMap((stmt) => [
        { blankLine: 'always', prev: '*', next: stmt },
        { blankLine: 'always', prev: stmt, next: '*' },
    ]),
];

export default defineConfigWithVueTs(
    vue.configs['flat/essential'],
    vueTsConfigs.recommended,
    {
        plugins: {
            import: importPlugin,
        },
        settings: {
            'import/resolver': {
                typescript: {
                    alwaysTryTypes: true,
                    project: './tsconfig.json',
                },
                node: true,
            },
        },
        rules: {
            'vue/multi-word-component-names': 'off',
            '@typescript-eslint/no-explicit-any': 'off',
            '@typescript-eslint/consistent-type-imports': [
                'error',
                {
                    prefer: 'type-imports',
                    fixStyle: 'separate-type-imports',
                },
            ],
            'import/order': [
                'error',
                {
                    groups: [
                        'builtin',
                        'external',
                        'internal',
                        'parent',
                        'sibling',
                        'index',
                    ],
                    alphabetize: { order: 'asc', caseInsensitive: true },
                },
            ],
            'import/consistent-type-specifier-style': [
                'error',
                'prefer-top-level',
            ],
        },
    },
    {
        plugins: {
            '@stylistic': stylistic,
        },
        rules: {
            '@stylistic/brace-style': [
                'error',
                '1tbs',
                { allowSingleLine: false },
            ],
            '@stylistic/padding-line-between-statements': [
                'error',
                ...paddingAroundControl,
            ],
        },
    },
    {
        ignores: [
            'vendor',
            'node_modules',
            'public',
            'bootstrap/ssr',
            'tailwind.config.js',
            // Build tooling, not application source: neither is in
            // tsconfig's `include`, so the typed-lint project service has
            // no program to check them against.
            'vite.config.ts',
            'vitest.config.ts',
            'resources/js/actions/**',
            'resources/js/routes/**',
            'resources/js/wayfinder/**',
            // Runtime files, root-owned litter from container crashes
            'storage',
        ],
    },
    prettier,
    {
        plugins: {
            '@stylistic': stylistic,
        },
        rules: {
            curly: ['error', 'all'],
            '@stylistic/brace-style': [
                'error',
                '1tbs',
                { allowSingleLine: false },
            ],
        },
    },
    {
        files: [
            'resources/js/**/*.{vue,ts,js}',
            'app-modules/*/resources/js/**/*.{vue,ts,js}',
        ],
        plugins: {
            konventix: konventixPlugin,
        },
        rules: {
            'konventix/no-palette-colors': 'error',
            'konventix/no-link-wrapping-button': 'error',
        },
    },
    {
        /*
          ADR-0075: one way to draw a table, one way to link from it, one way
          to confirm. Allow-listed files have a reason each.
        */
        files: [
            'resources/js/**/*.{vue,ts,js}',
            'app-modules/*/resources/js/**/*.{vue,ts,js}',
        ],
        // Test files quote the forbidden snippets as fixtures. No source file
        // needs an exception: declarations named confirm are not calls.
        ignores: ['**/*.test.ts'],
        plugins: { konventix: konventixPlugin },
        rules: { 'konventix/no-window-confirm': 'error' },
    },
    {
        files: ['resources/js/**/*.vue', 'app-modules/*/resources/js/**/*.vue'],
        // The catalogue draws tables; the three grids are matrices, not lists.
        ignores: [
            'resources/js/components/ui/table/**',
            'app-modules/competition/resources/js/components/bracket/BracketTable.vue',
            'app-modules/agenda/resources/js/components/ProgrammeGrid.vue',
            'app-modules/competition/resources/js/components/admin/board/PlanTab.vue',
        ],
        plugins: { konventix: konventixPlugin },
        rules: { 'konventix/no-raw-table': 'error' },
    },
    {
        files: [
            'resources/js/**/*.{vue,ts}',
            'app-modules/*/resources/js/**/*.{vue,ts}',
        ],
        ignores: [
            'resources/js/components/ui/**',
            'resources/js/components/admin/data-table/**',
            '**/*.test.ts',
        ],
        plugins: { konventix: konventixPlugin },
        rules: { 'konventix/no-hand-rolled-cell-links': 'error' },
    },
    {
        /*
          ADR-0068 §9: every word a person reads comes from the catalog. Text
          in a template, or in an attribute a person reads or hears, goes
          through `$t()`. The allowlist holds symbols, punctuation and units
          only; a word that fails here gets a key, never an allowlist entry.
          A proper name, a code identifier or an example value is not prose:
          write it as an expression (`{{ 'Steam' }}`, `<code>{{ 'agb' }}</code>`,
          `:placeholder="'you@example.com'"`) so it reads as verbatim on purpose.
          The vendored shadcn-vue components are excluded: they take their
          words from the caller.
        */
        files: ['resources/js/**/*.vue', 'app-modules/*/resources/js/**/*.vue'],
        ignores: ['resources/js/components/ui/**'],
        rules: {
            'vue/no-bare-strings-in-template': [
                'error',
                {
                    allowlist: [
                        '(',
                        ')',
                        ',',
                        '.',
                        '&',
                        '+',
                        '-',
                        '=',
                        '*',
                        '/',
                        '#',
                        '%',
                        '!',
                        '?',
                        ':',
                        '[',
                        ']',
                        '{',
                        '}',
                        '<',
                        '>',
                        '·',
                        '•',
                        '‐',
                        '–',
                        '—',
                        '−',
                        '|',
                        '…',
                        '€',
                        '×',
                        '@',
                        '“',
                        '”',
                        '„',
                        '←',
                        '→',
                        '●',
                        'mm',
                    ],
                    attributes: {
                        '/.+/': [
                            'title',
                            'aria-label',
                            'aria-placeholder',
                            'aria-roledescription',
                            'aria-valuetext',
                            'placeholder',
                            'alt',
                            'label',
                            'description',
                        ],
                    },
                    directives: ['v-text'],
                },
            ],
        },
    },
    {
        /*
          ADR-0074: the themed primitives take radius, border and shadow from
          their element group. Only the migrated folders: sidebar and
          skeleton are console chrome, avatar draws circles. Brand pages have
          their own block below (plan slice 5b).
        */
        files: [
            'resources/js/components/ui/{alert,alert-dialog,badge,button,calendar,card,checkbox,combobox,dialog,dropdown-menu,input,navigation-menu,popover,select,sheet,sonner,textarea,tooltip}/**',
        ],
        plugins: {
            konventix: konventixPlugin,
        },
        rules: {
            'konventix/no-raw-shape-utilities': 'error',
        },
    },
    {
        // ui/table: rows divide with one-sided borders, so sides are legal here.
        files: ['resources/js/components/ui/table/**'],
        plugins: { konventix: konventixPlugin },
        rules: {
            'konventix/no-raw-shape-utilities': ['error', BRAND_SHAPE_OPTIONS],
        },
    },
    {
        /*
          ADR-0074, plan slice 5b: every page and component a brand page
          draws takes radius, border and shadow from the element groups.
          Circles and one-sided dividers stay legal (BRAND_SHAPE_OPTIONS);
          the scope and its console-only list live in
          contrib/eslint/brand-shape-scope.js, proven by
          resources/js/lib/brandShapeScope.test.ts.
        */
        files: brandShapeGuardFiles,
        ignores: brandShapeGuardIgnores,
        plugins: {
            konventix: konventixPlugin,
        },
        rules: {
            'konventix/no-raw-shape-utilities': ['error', BRAND_SHAPE_OPTIONS],
        },
    },
    {
        /*
          #653 AP3: the shell is on every page of its layout. A wayfinder
          route module imports the modules of its sub-routes, so one barrel
          import (`@/routes/admin` alone pulled 100 chunks) put the route
          definitions of the whole console into every console page's preload
          closure. Shell files take URLs from shared props (`admin.dashboardUrl`,
          the nav items) or import a small leaf module from the allow-list
          below; add to it only after `npm run layout:manifest-check` still
          passes. Pages and lazily loaded components are not shell and may
          import what they need.
        */
        files: [
            'resources/js/app.ts',
            'resources/js/layouts/**/*.{vue,ts}',
            'resources/js/components/{AppTopbar,AppSidebarHeader,AppContent,AppFooter,NavUser,UserMenuContent,Breadcrumbs,EmailVerificationBanner,OperatorPresenceNotice}.vue',
            'resources/js/components/admin/{AdminSidebar,AdminSidebarSearch,AdminNavGroup,AdminNavLink,AdminFavoritesNav,AdminSelectionBar,AdminInstanceVersion}.vue',
            'resources/js/lib/settingsSections.ts',
        ],
        rules: {
            'no-restricted-imports': [
                'error',
                {
                    patterns: [
                        {
                            // A regex, not globs: gitignore-style negation
                            // cannot re-include below an excluded parent.
                            // The root module `@/routes` has no sub-route
                            // imports and stays allowed.
                            regex: '^@/(routes|actions)/(?!(home|profile|settings|platform/session|admin/selection|appearance|linked-accounts|notification-preferences|privacy|security|verification)$).+$',
                            message:
                                'Shell files must not import wayfinder route modules: they pull sub-route modules into every page of the layout (#653). Use URLs from shared props, or add a small leaf module to the allow-list in eslint.config.js.',
                        },
                    ],
                },
            ],
        },
    },
    {
        /*
          Vendored shadcn-vue components. They are deliberately NOT ignored, so
          that `konventix/no-palette-colors` covers them — they are the largest
          surface where a palette utility could sneak in via `shadcn-vue add`.
          Everything that would merely rewrite generated code is switched off so
          `eslint --fix` never churns them. Keep this block last.
        */
        files: ['resources/js/components/ui/**'],
        rules: {
            'import/order': 'off',
            'import/consistent-type-specifier-style': 'off',
            '@typescript-eslint/consistent-type-imports': 'off',
            '@stylistic/brace-style': 'off',
            '@stylistic/padding-line-between-statements': 'off',
            curly: 'off',
        },
    },
);
