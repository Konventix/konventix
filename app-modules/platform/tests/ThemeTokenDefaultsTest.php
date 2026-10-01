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
