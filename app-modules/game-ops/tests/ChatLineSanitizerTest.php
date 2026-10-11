<?php

declare(strict_types=1);

use Konventix\GameOps\Chat\ChatLineSanitizer;

/** Combining marks are not rcon-active and carry whole scripts (#430-6). */
it('keeps combining marks so a Devanagari line survives', function (): void {
    expect(ChatLineSanitizer::forRcon('नमस्ते दोस्तों'))->toBe('नमस्ते दोस्तों');
});

it('composes an accent given as a combining mark and still removes rcon characters', function (): void {
    expect(ChatLineSanitizer::forRcon("cafe\u{0301}\"; quit"))->toBe('café quit');
});

it('keeps a mark that does not compose', function (): void {
    expect(ChatLineSanitizer::forRcon("x\u{0338}y"))->not->toBeNull()
        ->and(ChatLineSanitizer::forRcon("k\u{0903}"))->toBe("k\u{0903}");
});

it('stays a fixed point with combining marks', function (): void {
    $once = ChatLineSanitizer::forRcon('क्षत्रिय ; x');

    expect(ChatLineSanitizer::forRcon((string) $once))->toBe($once);
});
