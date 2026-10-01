<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Konventix\Platform\Actions\EnsureBrandTheme;

/*
 * A brand's theme travels the real path (ADR-0074): brand row → brand theme
 * → compiled file → `themeSelection` → the root template's head, where an
 * inline script inserts one stylesheet link. The pre-v3 inline token block
 * (`konventix-brand-tokens`, ADR-0008) is gone.
 */
beforeEach(function (): void {
    Storage::fake('media');
});

test('a brand without a theme renders neither a theme loader nor a token block', function () {
    $this->withBrand();

    $this->get(route('home'))
        ->assertOk()
        ->assertDontSee('konventix-theme-selection')
        ->assertDontSee('konventix-brand-tokens');
});

test('the brand theme is loaded as a stylesheet file chosen in the head', function () {
    $brand = $this->withBrand();
    $brand->update(['theme_tokens' => ['accent' => 'hsl(210 90% 45%)', 'on-accent' => '#ffffff']]);
    $theme = app(EnsureBrandTheme::class)->handle($brand);

    $html = (string) $this->get(route('home'))->assertOk()->getContent();

    expect($html)->toContain('<script type="application/json" id="konventix-theme-selection">')
        ->toContain('"url":"'.$theme->stylesheetUrl().'"')
        ->toContain('bootThemeFromHead(document);')
        ->toContain('<noscript><link rel="stylesheet" href="'.$theme->stylesheetUrl().'"></noscript>')
        ->not->toContain('konventix-brand-tokens')
        ->not->toContain('export function');
});

test('a theme name cannot close the script element it is rendered into', function () {
    $brand = $this->withBrand();
    $brand->update(['name' => '</script><script>alert(1)</script>']);
    app(EnsureBrandTheme::class)->handle($brand);

    $html = (string) $this->get(route('home'))->assertOk()->getContent();

    // Derivation: JSON_HEX_TAG writes `<` and `>` as \u003C and \u003E, so
    // the brand theme's name (the brand's name) arrives inert.
    expect($html)->not->toContain('</script><script>alert(1)</script>')
        ->toContain('\u003C/script\u003E\u003Cscript\u003Ealert(1)\u003C/script\u003E');
});

test('a brand name cannot end the server-rendered title element', function () {
    $brand = $this->withBrand();
    $brand->update(['name' => 'A</title><script>alert(1)</script>']);

    $html = (string) $this->get(route('home'))->assertOk()->getContent();

    // Derivation: documentTitle() escapes the brand-name suffix, so with SSR
    // the title reads `… - A&lt;/title&gt;…`; without SSR there is no title
    // element and the raw sequence is absent either way.
    expect($html)->not->toContain('</title><script>alert(1)');
});
