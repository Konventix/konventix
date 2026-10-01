<?php

declare(strict_types=1);

use Konventix\Platform\Data\ThemeDocumentData;
use Konventix\Platform\Data\ThemeFontsData;
use Konventix\Platform\Data\ThemeShapeData;
use Konventix\Platform\Data\ThemeShapeGroupData;
use Konventix\Platform\Theming\ThemeFontFace;
use Konventix\Platform\Theming\ThemeStylesheet;

/**
 * The theme file is the only way a theme reaches a browser (ADR-0074,
 * D-THM-05). It declares what differs from the platform defaults in
 * resources/css/app.css and nothing else, so a brand migrated from the
 * pre-v3 columns gets exactly the declarations the old inline block had.
 */
const THEME_FILE_HEADER = "/* konventix.brand-theme/v3 */\n";

it('compiles a pre-v3 brand theme into exactly the declarations the old root template injected', function (): void {
    $document = ThemeDocumentData::ofLegacyColumns(
        ['on-accent' => '#ffffff', 'accent' => 'hsl(210 90% 45%)'],
        ['accent' => 'hsl(210 90% 70%)'],
    );

    $css = ThemeStylesheet::compile($document, []);

    // Derivation: colour overrides in TokenCatalog::names() order (accent
    // comes before on-accent there), no shape line because the shape is the
    // default, no font line because no font is set, dark only where a dark
    // override exists.
    expect($css)->toBe(THEME_FILE_HEADER
        ."html:root{--accent:hsl(210 90% 45%);--on-accent:#ffffff}\n"
        ."html:root.dark{--accent:hsl(210 90% 70%)}\n")
        ->and(ThemeStylesheet::declarationsIn($css, 'html:root'))->toBe(['accent' => 'hsl(210 90% 45%)', 'on-accent' => '#ffffff'])
        ->and(ThemeStylesheet::declarationsIn($css, 'html:root.dark'))->toBe(['accent' => 'hsl(210 90% 70%)']);
});

it('writes nothing but the header for the platform defaults', function (): void {
    expect(ThemeStylesheet::compile(ThemeDocumentData::defaults(), []))->toBe(THEME_FILE_HEADER);
});

it('declares only the shape fields a theme changes, both overlay shadows at once', function (): void {
    $shape = ThemeShapeData::defaults();
    $shape->controls = new ThemeShapeGroupData(radius: 0, borderWidth: 2, borderStyle: 'solid', shadow: 'none', shadowX: 2, shadowY: 2, shadowColor: 'text');
    $shape->overlays = new ThemeShapeGroupData(radius: 8, borderWidth: 1, borderStyle: 'solid', shadow: 'hard', shadowX: 4, shadowY: 4, shadowColor: 'text');

    $document = ThemeDocumentData::ofParts([], [], $shape, null);

    // Derivation: controls radius 0 ≠ 6 and width 2 ≠ 1 are declared, style
    // solid = default is not; "none" is the transparent shadow Tailwind's
    // own shadow-none uses (a bare `none` would break the composed
    // box-shadow list); overlays keep radius 8 and width 1 (defaults) and
    // their hard shadow lands on both overlay shadow variables.
    expect(ThemeStylesheet::compile($document, []))->toBe(THEME_FILE_HEADER
        .'html:root{--controls-radius:0px;--controls-border-width:2px;--controls-shadow:0 0 #0000;'
        ."--overlays-shadow:4px 4px 0 0 var(--text);--overlays-shadow-menu:4px 4px 0 0 var(--text)}\n");
});

it('is the same file for the same theme and a different one after a change', function (): void {
    $first = ThemeStylesheet::compile(ThemeDocumentData::ofParts(['accent' => 'hsl(210 90% 45%)'], [], null, null), []);
    $again = ThemeStylesheet::compile(ThemeDocumentData::ofParts(['accent' => 'hsl(210 90% 45%)'], [], null, null), []);
    $changed = ThemeStylesheet::compile(ThemeDocumentData::ofParts(['accent' => 'hsl(210 90% 40%)'], [], null, null), []);

    expect($again)->toBe($first)->and($changed)->not->toBe($first);
});

it('writes a font face per style and points the font tokens at the families', function (): void {
    $document = ThemeDocumentData::ofParts([], [], null, new ThemeFontsData(heading: 'Press Start 2P', body: 'VT323'));

    $faces = [
        new ThemeFontFace('VT323', '/theme-assets/fonts/01J0000000000000000000VT32/0123456789abcdef.woff2', [400], ['normal']),
        new ThemeFontFace('Press Start 2P', '/theme-assets/fonts/01J00000000000000000000PS2/fedcba9876543210.woff2', [700, 400], ['italic', 'normal']),
        // Not referenced by the document: never written.
        new ThemeFontFace('Comic Neue', '/theme-assets/fonts/01J00000000000000000000CN1/1111111111111111.woff2', [400], ['normal']),
    ];

    $stack = ThemeStylesheet::DEFAULT_FONT_STACK;

    // Derivation: faces sorted by family ("Press Start 2P" < "VT323"), one
    // rule per style in normal-then-italic order, a weight range written as
    // "min max"; the body font falls back to the platform stack, the heading
    // font to whatever the body font is.
    expect(ThemeStylesheet::compile($document, $faces))->toBe(THEME_FILE_HEADER
        .'@font-face{font-family:"Press Start 2P";font-style:normal;font-weight:400 700;font-display:swap;src:url("/theme-assets/fonts/01J00000000000000000000PS2/fedcba9876543210.woff2") format("woff2")}'."\n"
        .'@font-face{font-family:"Press Start 2P";font-style:italic;font-weight:400 700;font-display:swap;src:url("/theme-assets/fonts/01J00000000000000000000PS2/fedcba9876543210.woff2") format("woff2")}'."\n"
        .'@font-face{font-family:"VT323";font-style:normal;font-weight:400;font-display:swap;src:url("/theme-assets/fonts/01J0000000000000000000VT32/0123456789abcdef.woff2") format("woff2")}'."\n"
        .'html:root{--body-font:"VT323", '.$stack.';--heading-font:"Press Start 2P", var(--body-font)}'."\n");
});

it('drops whatever it cannot write safely', function (): void {
    $document = ThemeDocumentData::ofParts(
        ['accent' => 'red;}body{display:none', 'evil' => '#000000'],
        [],
        null,
        new ThemeFontsData(heading: 'Bad"Font;}', body: null),
    );

    $faces = [new ThemeFontFace('Bad"Font;}', 'https://evil.example/x.woff2', [400], ['normal'])];

    // Derivation: "red;…" is no colour, "evil" is no catalogue token, the
    // family fails ThemeStylesheet::FAMILY_PATTERN and the URL is not a
    // root-relative path — nothing is left to declare.
    expect(ThemeStylesheet::compile($document, $faces))->toBe(THEME_FILE_HEADER);
});

it('writes no font face for a URL that is not a plain root-relative path', function (): void {
    $document = ThemeDocumentData::ofParts([], [], null, new ThemeFontsData(heading: null, body: 'VT323'));

    // Derivation: the family is valid and referenced, so only SAFE_URL can
    // drop these: absolute URL, quote and parenthesis breaking out of url(),
    // and a trailing newline.
    $faces = [
        new ThemeFontFace('VT323', 'https://evil.example/f.woff2', [400], ['normal']),
        new ThemeFontFace('VT323', '/x.woff2")}body{display:none', [400], ['normal']),
        new ThemeFontFace('VT323', '/x).woff2', [400], ['normal']),
        new ThemeFontFace('VT323', "/theme-assets/fonts/a.woff2\n", [400], ['normal']),
    ];

    expect(ThemeStylesheet::compile($document, $faces))->not->toContain('@font-face')
        ->and(ThemeStylesheet::declarationsIn(ThemeStylesheet::compile($document, $faces), 'html:root'))->toHaveKey('body-font');
});

it('does not let a trailing newline pass the family and value patterns', function (): void {
    // Derivation: `$` matches before a final "\n", `\z` does not.
    $document = ThemeDocumentData::ofParts(['accent' => "hsl(210 90% 45%)\n"], [], null, new ThemeFontsData(heading: "Foo\n", body: null));

    expect(ThemeStylesheet::isFamily("Foo\n"))->toBeFalse()
        ->and(ThemeStylesheet::isFamily('Foo'))->toBeTrue()
        ->and(ThemeStylesheet::compile($document, []))->toBe(THEME_FILE_HEADER);
});
