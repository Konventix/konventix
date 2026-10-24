<?php

declare(strict_types=1);

use Konventix\Event\Data\MapLinksData;

/**
 * D-EVT-18: the server builds every URL "Open in maps" can lead to. The page
 * only chooses among them, so the encoding is what has to be right.
 */
it('builds a link for each target from one point', function (): void {
    $links = MapLinksData::ofPlace('Congress Centrum', '53.5511000', '9.9937000');

    expect($links)->toBeInstanceOf(MapLinksData::class)
        ->and($links->openStreetMapUrl)->toBe('https://www.openstreetmap.org/?mlat=53.5511&mlon=9.9937#map=18/53.5511/9.9937')
        ->and($links->googleMapsUrl)->toBe('https://www.google.com/maps/search/?api=1&query=53.5511%2C9.9937')
        ->and($links->appleMapsUrl)->toBe('https://maps.apple.com/?ll=53.5511,9.9937&q=Congress%20Centrum')
        ->and($links->geoUri)->toBe('geo:53.5511,9.9937?q=53.5511,9.9937(Congress%20Centrum)');
});

it('keeps seven decimals of a coordinate with many and drops the zeros the database pads', function (): void {
    $many = MapLinksData::ofPlace('A', 53.551100123456789, -9.99370098765432);
    $padded = MapLinksData::ofPlace('A', '-0.1278000', '10.0000000');

    expect($many->geoUri)->toBe('geo:53.5511001,-9.993701?q=53.5511001,-9.993701(A)')
        ->and($many->googleMapsUrl)->toEndWith('query=53.5511001%2C-9.993701')
        ->and($padded->geoUri)->toBe('geo:-0.1278,10?q=-0.1278,10(A)');
});

it('never writes a coordinate in exponent notation', function (): void {
    // (string) 0.00001 is "1.0E-5", which no map understands.
    $small = MapLinksData::ofPlace('A', 0.00001, 1.0E-9);

    expect($small->geoUri)->toBe('geo:0.00001,0?q=0.00001,0(A)')
        ->and($small->openStreetMapUrl)->not->toContain('E');
});

it('writes a point on the equator or the meridian as zero, not as minus zero', function (): void {
    $links = MapLinksData::ofPlace('A', -0.00000001, 0);

    expect($links->geoUri)->toBe('geo:0,0?q=0,0(A)');
});

it('encodes a name with brackets, ampersands and non-ASCII letters', function (): void {
    $links = MapLinksData::ofPlace('Café "Zur Post" (Halle A) & Co. #1? 50%', 53.5, 9.9);

    $label = 'Caf%C3%A9%20%22Zur%20Post%22%20%28Halle%20A%29%20%26%20Co.%20%231%3F%2050%25';

    // The only brackets left are the pair that wraps the label.
    expect($links->geoUri)->toBe("geo:53.5,9.9?q=53.5,9.9({$label})")
        ->and(substr_count($links->geoUri, '('))->toBe(1)
        ->and(substr_count($links->geoUri, ')'))->toBe(1)
        ->and($links->appleMapsUrl)->toBe("https://maps.apple.com/?ll=53.5,9.9&q={$label}");
});

it('encodes umlauts as UTF-8', function (): void {
    $links = MapLinksData::ofPlace('Bürgerhaus Köln', 50.9375, 6.9603);

    expect($links->geoUri)->toContain('(B%C3%BCrgerhaus%20K%C3%B6ln)')
        ->and($links->appleMapsUrl)->toEndWith('&q=B%C3%BCrgerhaus%20K%C3%B6ln');
});

it('collapses whitespace in a name, line breaks included', function (): void {
    $links = MapLinksData::ofPlace("  Hall \n  North\t ", 53.5, 9.9);

    expect($links->geoUri)->toBe('geo:53.5,9.9?q=53.5,9.9(Hall%20North)');
});

it('labels only the targets that take a label', function (): void {
    $links = MapLinksData::ofPlace('Congress Centrum', 53.5511, 9.9937);

    // OpenStreetMap and Google Maps pin coordinates; a name there would be a
    // search term that moves the pin.
    expect($links->openStreetMapUrl)->not->toContain('Congress')
        ->and($links->googleMapsUrl)->not->toContain('Congress');
});

it('falls back to the coordinates when the name is empty', function (): void {
    $links = MapLinksData::ofPlace('   ', 53.5, 9.9);

    expect($links->geoUri)->toBe('geo:53.5,9.9?q=53.5,9.9')
        ->and($links->appleMapsUrl)->toBe('https://maps.apple.com/?ll=53.5,9.9&q=53.5%2C9.9');
});

it('gives no link for half a coordinate', function (): void {
    expect(MapLinksData::ofPlace('A', 53.5, null))->toBeNull()
        ->and(MapLinksData::ofPlace('A', null, 9.9))->toBeNull()
        ->and(MapLinksData::ofPlace('A', null, null))->toBeNull();
});

it('gives no link for a value that is no coordinate', function (): void {
    expect(MapLinksData::ofPlace('A', 'north', '9.9'))->toBeNull()
        ->and(MapLinksData::ofPlace('A', '', ''))->toBeNull()
        ->and(MapLinksData::ofPlace('A', 90.5, 9.9))->toBeNull()
        ->and(MapLinksData::ofPlace('A', -90.0000001, 9.9))->toBeNull()
        ->and(MapLinksData::ofPlace('A', 53.5, 180.5))->toBeNull()
        ->and(MapLinksData::ofPlace('A', INF, 9.9))->toBeNull()
        ->and(MapLinksData::ofPlace('A', NAN, 9.9))->toBeNull();
});

it('accepts the poles and the antimeridian', function (): void {
    expect(MapLinksData::ofPlace('A', 90, 180))->toBeInstanceOf(MapLinksData::class)
        ->and(MapLinksData::ofPlace('A', -90, -180))->toBeInstanceOf(MapLinksData::class);
});
