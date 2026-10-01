<?php

declare(strict_types=1);

use Konventix\Platform\Theming\ShapeCatalog;
use Konventix\Platform\Theming\ThemeStylesheet;

/**
 * resources/css/app.css states the shape defaults as CSS (ADR-0074), and
 * every derived step reproduces the utility a primitive used before the
 * group tokens existed — so the migration in Task 2.2 changes no computed
 * value. ShapeCatalog mirrors the defaults in pixels at a 16px root, where
 * a compiled theme compares against them.
 */
it('states the shape defaults as the values the primitives used before', function (): void {
    // Whitespace-normalised: prettier wraps the long shadow values.
    $css = (string) preg_replace('/\s+/', ' ', (string) file_get_contents(resource_path('css/app.css')));

    foreach ([
        // was rounded-md = calc(var(--radius) - 2px)
        '--controls-radius: calc(var(--radius) - 2px);',
        // was rounded-xl = 0.75rem (Tailwind's own, not overridden here)
        '--surfaces-radius: 0.75rem;',
        // was rounded-lg = var(--radius)
        '--overlays-radius: var(--radius);',
        '--controls-border-width: 1px;',
        '--controls-border-style: solid;',
        '--surfaces-border-width: 1px;',
        '--surfaces-border-style: solid;',
        '--overlays-border-width: 1px;',
        '--overlays-border-style: solid;',
        // was shadow-xs, shadow-sm, shadow-lg, shadow-md (Tailwind 4.3 theme.css)
        '--controls-shadow: 0 1px 2px 0 rgb(0 0 0 / 0.05);',
        '--surfaces-shadow: 0 1px 3px 0 rgb(0 0 0 / 0.1), 0 1px 2px -1px rgb(0 0 0 / 0.1);',
        '--overlays-shadow: 0 10px 15px -3px rgb(0 0 0 / 0.1), 0 4px 6px -4px rgb(0 0 0 / 0.1);',
        '--overlays-shadow-menu: 0 4px 6px -1px rgb(0 0 0 / 0.1), 0 2px 4px -2px rgb(0 0 0 / 0.1);',
        // checkbox rounded-[4px]; badge rounded-full; alert rounded-lg; menus
        // rounded-md; menu items rounded-sm; close buttons rounded-xs; tooltip
        // arrow rounded-[2px]
        '--radius-controls-inner: min(4px, var(--controls-radius));',
        '--radius-controls-pill: calc(var(--controls-radius) * infinity);',
        '--radius-surfaces-panel: max(0px, calc(var(--surfaces-radius) - 0.25rem));',
        '--radius-overlays-menu: max(0px, calc(var(--overlays-radius) - 2px));',
        '--radius-overlays-item: max(0px, calc(var(--overlays-radius) - 4px));',
        '--radius-overlays-xs: min(0.125rem, var(--overlays-radius));',
        '--radius-overlays-arrow: min(2px, var(--overlays-radius));',
        '@utility edge-controls {',
        '@utility edge-surfaces {',
        '@utility edge-overlays {',
        '@utility edge-overlays-t {',
        '@utility edge-overlays-r {',
        '@utility edge-overlays-b {',
        '@utility edge-overlays-l {',
        // the mappings the components actually use
        '--radius-controls: var(--controls-radius);',
        '--radius-surfaces: var(--surfaces-radius);',
        '--radius-overlays: var(--overlays-radius);',
        '--shadow-controls: var(--controls-shadow);',
        '--shadow-surfaces: var(--surfaces-shadow);',
        '--shadow-overlays: var(--overlays-shadow);',
        '--shadow-overlays-menu: var(--overlays-shadow-menu);',
        // the dark island: a .scheme-light pane inside .dark stays light
        '@custom-variant dark (&:is(.dark *):not(:where(.scheme-light, .scheme-light *)));',
    ] as $line) {
        expect($css)->toContain($line);
    }
});

it('mirrors the defaults in pixels at a 16px root', function (): void {
    // Derivation: --radius is 0.5rem = 8px at 16px; controls 8 - 2 = 6,
    // surfaces 0.75rem = 12, overlays 8.
    expect(array_map(fn (array $group): int => $group['radius'], ShapeCatalog::defaults()))
        ->toBe(['controls' => 6, 'surfaces' => 12, 'overlays' => 8])
        ->and(array_map(fn (array $group): string => $group['shadow'], ShapeCatalog::defaults()))
        ->toBe(['controls' => 'soft', 'surfaces' => 'soft', 'overlays' => 'soft']);
});

it('keeps the preview light pane a dark-variant island', function (): void {
    // ThemePreview renders a light pane inside pages that may be .dark; the
    // pane must carry .scheme-light, which the dark variant excludes.
    $vue = (string) file_get_contents(resource_path('js/components/admin/theme/ThemePreview.vue'));

    expect($vue)->toContain("pane.scheme === 'dark' ? 'dark' : 'scheme-light'");
});

it('gives headings and body their own font tokens, the platform font by default', function (): void {
    $css = (string) preg_replace('/\s+/', ' ', (string) file_get_contents(resource_path('css/app.css')));

    // Derivation: the body stack is the one `font-sans` resolved to before,
    // and headings follow the body until a theme names a heading font.
    expect($css)->toContain('--font-sans: var(--body-font);')
        ->toContain('--font-heading: var(--heading-font);')
        ->toContain('--body-font: '.ThemeStylesheet::DEFAULT_FONT_STACK.';')
        ->toContain('--heading-font: var(--body-font);')
        ->toContain(':where(h1, h2, h3, h4, h5, h6) { font-family: var(--heading-font); }')
        ->not->toContain('--font-sans: Instrument Sans');

    // The browser mirror (themeFonts.ts) carries the same stack.
    expect((string) file_get_contents(resource_path('js/lib/themeFonts.ts')))
        ->toContain('"'.ThemeStylesheet::DEFAULT_FONT_STACK.'"');
});

it('states the slice-5b steps as the values the pages used before', function (): void {
    // Whitespace-normalised, and Prettier's line breaks inside parentheses
    // folded away, so a wrapped calc() still reads as one line.
    $css = (string) preg_replace(
        ['/\s+/', '/\(\s+/', '/\s+\)/'],
        [' ', '(', ')'],
        (string) file_get_contents(resource_path('css/app.css')),
    );

    foreach ([
        // was rounded = 0.25rem: min(0.25rem, 0.5rem - 2px) is 0.25rem at any root ≥ 8px
        '--radius-controls-xs: min(0.25rem, var(--controls-radius));',
        // was rounded-sm = calc(var(--radius) - 4px) = (0.5rem - 2px) - 2px
        '--radius-controls-sm: max(0px, calc(var(--controls-radius) - 2px));',
        // was rounded-lg = 0.5rem = (0.5rem - 2px) + 2px; square at radius 0
        '--radius-controls-lg: calc(var(--controls-radius) + min(2px, var(--controls-radius)));',
        // was rounded-md = 0.5rem - 2px = 0.75rem - 0.25rem - 2px
        '--radius-surfaces-inset: max(0px, calc(var(--surfaces-radius) - 0.25rem - 2px));',
        // was rounded-2xl = 1rem = 0.75rem × 4 / 3
        '--radius-surfaces-hero: calc(var(--surfaces-radius) * 4 / 3);',
        // was the bare shadow (= shadow-sm's value) on the brand bar's flyout
        '--overlays-shadow-flyout: 0 1px 3px 0 rgb(0 0 0 / 0.1), 0 1px 2px -1px rgb(0 0 0 / 0.1);',
        // was vue-sonner's own toast shadow, 0px 4px 12px rgba(0, 0, 0, 0.1)
        '--overlays-shadow-toast: 0 4px 12px rgb(0 0 0 / 0.1);',
        '--shadow-overlays-flyout: var(--overlays-shadow-flyout);',
        '@utility edge-surfaces-dashed { border-width: var(--surfaces-border-width); border-style: dashed; }',
        '@utility edge-controls-flat { border-width: var(--controls-flat-border-width, 0px); border-style: var(--controls-border-style); }',
        '@utility border-controls-flat { border-color: var(--controls-flat-border-color, transparent); }',
        '@utility shadow-controls-flat { --tw-shadow: var(--controls-flat-shadow, 0 0 #0000); box-shadow: var(--controls-flat-shadow); }',
        '@utility shadow-surfaces-flat { --tw-shadow: var(--surfaces-flat-shadow, 0 0 #0000); box-shadow: var(--surfaces-flat-shadow); }',
        "html [data-sonner-toast][data-styled='true'] { border-width: var(--overlays-border-width); border-style: var(--overlays-border-style); box-shadow: var(--overlays-shadow-toast); }",
        "html [data-sonner-toast][data-styled='true']:focus-visible { box-shadow: var(--overlays-shadow-toast), 0 0 0 2px rgb(0 0 0 / 0.2); }",
    ] as $line) {
        expect($css)->toContain($line);
    }
});

it('leaves the flat variables to the theme file', function (): void {
    // Plan "Resolved" 22: undeclared, an element that is flat by default
    // computes exactly as before; only a compiled theme declares them.
    $css = (string) file_get_contents(resource_path('css/app.css'));

    foreach (['--controls-flat-border-width:', '--controls-flat-border-color:', '--controls-flat-shadow:', '--surfaces-flat-shadow:'] as $declaration) {
        expect($css)->not->toContain($declaration);
    }
});
