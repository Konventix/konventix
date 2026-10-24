<?php

declare(strict_types=1);

use Konventix\Messaging\Mail\MailColor;
use Konventix\Platform\Theming\TokenCatalog;

/**
 * Mail wears `#rrggbb` (#629): the theme's CSS Color 4 strings are what a
 * browser reads and Outlook's Word engine or a webmail sanitizer drops.
 */
it('turns every colour shape the theme validator accepts into plain hex', function (string $value, string $expected): void {
    expect(MailColor::hex($value))->toBe($expected);
})->with([
    'catalogue accent, hsl with spaces' => ['hsl(0 0% 9%)', '#171717'],
    'catalogue on-accent, hsl with spaces' => ['hsl(0 0% 98%)', '#fafafa'],
    'hsl with commas' => ['hsl(210, 50%, 40%)', '#336699'],
    'hsl with commas and no spaces' => ['hsl(210,50%,40%)', '#336699'],
    'hsl with a hue unit' => ['hsl(120deg 100% 25%)', '#008000'],
    'hsl with a decimal hue and percentages' => ['hsl(210.0 50.0% 40.0%)', '#336699'],
    'hsl hue past a full turn wraps' => ['hsl(480 100% 50%)', '#00ff00'],
    'hsl hue of exactly a full turn is red' => ['hsl(360 100% 50%)', '#ff0000'],
    'hsl without saturation is a grey' => ['hsl(200 0% 50%)', '#808080'],
    'hsla keeps the colour and drops the alpha' => ['hsla(0, 100%, 50%, 0.5)', '#ff0000'],
    'hsl with a slash alpha' => ['hsl(0 100% 50% / 50%)', '#ff0000'],
    'rgb with commas' => ['rgb(250, 250, 250)', '#fafafa'],
    'rgb with spaces' => ['rgb(17 24 39)', '#111827'],
    'rgba drops the alpha' => ['rgba(17, 24, 39, 0.5)', '#111827'],
    'rgb past the range is clamped' => ['rgb(300 0 0)', '#ff0000'],
    'hex passes through' => ['#fde047', '#fde047'],
    'upper-case hex is lower-cased' => ['#FDE047', '#fde047'],
    'short hex is expanded' => ['#abc', '#aabbcc'],
    'surrounding whitespace is ignored' => ['  hsl(0 0% 9%) ', '#171717'],
]);

it('answers null for a value that is none of those shapes', function (string $value): void {
    expect(MailColor::hex($value))->toBeNull();
})->with([
    'empty' => [''],
    'a word' => ['not-a-colour'],
    'a named colour' => ['red'],
    'a colour function the validator does not know' => ['oklch(0.5 0.1 200)'],
    'hsl without percentages' => ['hsl(0 0 9)'],
    'a custom property' => ['var(--accent)'],
    'rgb with two channels' => ['rgb(1 2)'],
    'hex of the wrong length' => ['#12345'],
]);

it('hands back the fallback, unchanged, when the value does not parse', function (): void {
    expect(MailColor::hexOr('garbage', '#171717'))->toBe('#171717')
        ->and(MailColor::hexOr('hsl(0 0% 98%)', '#171717'))->toBe('#fafafa');
});

it('converts every colour in the theme catalogue, light and dark', function (): void {
    foreach ([TokenCatalog::lightDefaults(), TokenCatalog::darkDefaults()] as $tokens) {
        foreach ($tokens as $value) {
            expect(MailColor::hex($value))->toMatch('/^#[0-9a-f]{6}$/');
        }
    }
});
