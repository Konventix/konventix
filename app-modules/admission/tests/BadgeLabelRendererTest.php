<?php

declare(strict_types=1);

use Konventix\Admission\Labels\BadgeFields;
use Konventix\Admission\Labels\BadgeLabelRenderer;

/**
 * The label image (#655, D-BDG-03, D-BDG-08): 1109 x 608 at 300 dpi, strictly
 * black and white, drawn only from the fields it is handed.
 */
function labelImage(string $png): GdImage
{
    $image = imagecreatefromstring($png) ?: throw new RuntimeException('not a png');
    imagepalettetotruecolor($image);

    return $image;
}

function labelBlackPixels(GdImage $image, int $x0, int $y0, int $x1, int $y1): int
{
    $count = 0;

    for ($y = $y0; $y < $y1; $y += 2) {
        for ($x = $x0; $x < $x1; $x += 2) {
            if ((imagecolorat($image, $x, $y) & 0xFFFFFF) === 0) {
                $count++;
            }
        }
    }

    return $count;
}

it('renders 1109 x 608 in reading orientation and 608 x 1109 rotated', function (): void {
    $renderer = new BadgeLabelRenderer;
    $fields = new BadgeFields(username: 'Frag0r', qrUrl: 'https://sxlan.de/u/Frag0r');

    [$w, $h] = getimagesizefromstring($renderer->png($fields, 0));
    [$rw, $rh] = getimagesizefromstring($renderer->png($fields, 90));

    expect([$w, $h])->toBe([1109, 608])
        ->and([$rw, $rh])->toBe([608, 1109]);
});

it('is a 1-bit black and white png', function (int $rotate): void {
    $png = (new BadgeLabelRenderer)->png(BadgeFields::sample(), $rotate);

    // IHDR: width(4) height(4) bit depth(1) colour type(1) at bytes 16..25.
    expect(substr($png, 0, 8))->toBe("\x89PNG\r\n\x1a\n")
        ->and(ord($png[24]))->toBe(1)
        ->and(ord($png[25]))->toBe(3);

    $image = labelImage($png);
    $seen = [];

    for ($y = 0; $y < imagesy($image); $y += 3) {
        for ($x = 0; $x < imagesx($image); $x += 3) {
            $seen[imagecolorat($image, $x, $y) & 0xFFFFFF] = true;
        }
    }

    expect(array_keys($seen))->each->toBeIn([0x000000, 0xFFFFFF]);
})->with([0, 90]);

it('states 300 dpi in the png, so a print path can take it dot for dot', function (int $rotate): void {
    $png = (new BadgeLabelRenderer)->png(new BadgeFields(username: 'Frag0r'), $rotate);

    $chunk = strpos($png, 'pHYs');

    expect($chunk)->not->toBeFalse()
        // 300 dpi in pixels per metre, the unit PNG stores.
        ->and(unpack('Nx/Ny', substr($png, (int) $chunk + 4, 8)))->toBe(['x' => 11811, 'y' => 11811]);
})->with([0, 90]);

it('draws the QR on the left only when it has a url', function (): void {
    $renderer = new BadgeLabelRenderer;
    $with = labelImage($renderer->png(new BadgeFields(username: 'Frag0r', qrUrl: 'https://sxlan.de/u/Frag0r')));
    $without = labelImage($renderer->png(new BadgeFields(username: 'Frag0r')));

    expect(labelBlackPixels($with, 24, 200, 378, 496))->toBeGreaterThan(2000)
        // Without a QR the username takes the full width from the margin.
        ->and(labelBlackPixels($without, 24, 200, 378, 496))->toBe(0)
        ->and(labelBlackPixels($without, 24, 24, 200, 180))->toBeGreaterThan(300);
});

it('shows each field only when it is given', function (): void {
    $renderer = new BadgeLabelRenderer;
    $blank = labelImage($renderer->png(new BadgeFields));

    // An empty label is entirely white.
    expect(labelBlackPixels($blank, 0, 0, 1109, 608))->toBe(0);

    $region = [
        'username' => [24, 24, 1093, 184],
        'seat' => [24, 184, 1093, 330],
        'ticket_type' => [24, 490, 1093, 592],
    ];

    $on = labelImage($renderer->png(new BadgeFields(username: 'Frag0r', seatLine: 'Seat G-12', ticketType: 'Besucher')));

    foreach ($region as [$x0, $y0, $x1, $y1]) {
        expect(labelBlackPixels($on, $x0, $y0, $x1, $y1))->toBeGreaterThan(100);
    }

    $noType = labelImage($renderer->png(new BadgeFields(username: 'Frag0r', seatLine: 'Seat G-12')));
    expect(labelBlackPixels($noType, 24, 490, 1093, 592))->toBe(0);

    $noSeat = labelImage($renderer->png(new BadgeFields(username: 'Frag0r', ticketType: 'Besucher')));
    expect(labelBlackPixels($noSeat, 24, 200, 1093, 330))->toBe(0);

    $name = labelImage($renderer->png(new BadgeFields(username: 'Frag0r', name: 'Max M.', ticketType: 'Besucher')));
    expect(labelBlackPixels($name, 24, 184, 1093, 260))->toBeGreaterThan(100);

    $handles = labelImage($renderer->png(new BadgeFields(username: 'Frag0r', socialHandles: [['network' => 'discord', 'handle' => 'frag0r']])));
    expect(labelBlackPixels($handles, 24, 184, 1093, 240))->toBeGreaterThan(100);
});

it('makes the name the headline when there is no username', function (): void {
    $image = labelImage((new BadgeLabelRenderer)->png(new BadgeFields(name: 'Max Mustermann')));

    expect(labelBlackPixels($image, 24, 24, 1093, 184))->toBeGreaterThan(300);
});

it('shrinks and then cuts long names inside the label', function (): void {
    $renderer = new BadgeLabelRenderer;
    $long = str_repeat('Wolfeschlegelsteinhausenbergerdorff', 4);
    $image = labelImage($renderer->png(new BadgeFields(username: $long, qrUrl: 'https://sxlan.de/u/x')));

    // Nothing is drawn beyond the right margin or into the QR column.
    expect(labelBlackPixels($image, 1097, 0, 1109, 608))->toBe(0)
        ->and(labelBlackPixels($image, 372, 24, 384, 184))->toBe(0)
        ->and(labelBlackPixels($image, 388, 24, 1093, 184))->toBeGreaterThan(300);
});

it('draws the ticket type as a white-on-black band', function (): void {
    $image = labelImage((new BadgeLabelRenderer)->png(new BadgeFields(ticketType: 'Crew: Orga')));

    // The band is mostly black.
    expect(labelBlackPixels($image, 24, 482, 1093, 592))->toBeGreaterThan(15000);
});
