<?php

declare(strict_types=1);

use Konventix\Platform\Theming\ThemeHeadScript;

/**
 * The server renders the stylesheet link the head script would pick
 * (D-THM-08, final review I2): a parser-created link blocks the first paint
 * in every browser. Both sides read the same cases, so PHP and
 * `pickThemeStylesheet()` cannot drift apart (themePicker.test.ts reads the
 * same file).
 */
// Read without the container: datasets resolve before the application boots.
dataset('theme picks', function (): array {
    /** @var list<array{case: string, selection: array<string, mixed>, url: string|null}> $cases */
    $cases = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/resources/js/lib/__fixtures__/themePicks.json'), true, flags: JSON_THROW_ON_ERROR);

    $dataset = [];

    foreach ($cases as $case) {
        $dataset[$case['case']] = [$case['selection'], $case['url']];
    }

    return $dataset;
});

it('picks the same stylesheet as the head script', function (array $selection, ?string $url): void {
    expect(ThemeHeadScript::pickedStylesheetUrl($selection))->toBe($url);
})->with('theme picks');

it('inlines a script that cannot close or comment out the element it is rendered into', function (): void {
    $source = strtolower(ThemeHeadScript::source());

    expect($source)->not->toContain('</script')
        ->not->toContain('<!--');
});
