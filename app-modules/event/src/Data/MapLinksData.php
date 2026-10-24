<?php

declare(strict_types=1);

namespace Konventix\Event\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Every way the public venue page can send a visitor to one place on a map
 * (D-EVT-18): the venue's entrance, a parking spot, a loading zone.
 *
 * The server builds all four URLs so the page ships no URL logic and no
 * provider knowledge beyond choosing among them. Nothing here is fetched:
 * the links are anchors, so no map provider receives a request — or the
 * coordinates — until the person picks one.
 *
 * - `openStreetMapUrl` is the link without JavaScript and on a desktop.
 * - `geoUri` hands an Android phone to the system's own app picker.
 * - `appleMapsUrl` opens the Maps app on an iPhone or iPad.
 * - `googleMapsUrl` is for the "Open with …" menu, shown everywhere.
 *
 * Built with `ofPlace()` — never name a static builder `from*` (.ai/rules/data.md).
 */
#[TypeScript]
final class MapLinksData extends Data
{
    /** Coordinates keep seven decimals, which is about a centimetre and what the venue columns store. */
    private const int DECIMALS = 7;

    public function __construct(
        public readonly string $openStreetMapUrl,
        public readonly string $googleMapsUrl,
        public readonly string $appleMapsUrl,
        public readonly string $geoUri,
    ) {}

    /**
     * The links to one point, labelled with its name where the target takes a
     * label (`geo:` and Apple Maps do; OpenStreetMap and Google Maps pin
     * coordinates without one).
     *
     * A pair is all or nothing: half a coordinate points at the Greenwich
     * meridian or the equator, which is worse than no link. A coordinate that
     * is not a number or lies off the globe gives no link either, instead of a
     * URL that sends someone to the wrong continent.
     */
    public static function ofPlace(string $name, string|int|float|null $latitude, string|int|float|null $longitude): ?self
    {
        $lat = self::coordinate($latitude, 90.0);
        $lon = self::coordinate($longitude, 180.0);

        if ($lat === null || $lon === null) {
            return null;
        }

        $point = $lat.','.$lon;
        $label = trim((string) preg_replace('/\s+/u', ' ', $name));

        return new self(
            openStreetMapUrl: sprintf('https://www.openstreetmap.org/?mlat=%s&mlon=%s#map=18/%s/%s', $lat, $lon, $lat, $lon),
            // The Maps URLs API (api=1) takes the comma percent-encoded.
            googleMapsUrl: 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($point),
            // `ll` centres the map, `q` drops a pin there and labels it.
            appleMapsUrl: 'https://maps.apple.com/?ll='.$point.'&q='.rawurlencode($label === '' ? $point : $label),
            // The label goes in parentheses after the point; encoding it keeps a
            // bracket or a `&` in a name from ending the label early.
            geoUri: 'geo:'.$point.'?q='.$point.($label === '' ? '' : '('.rawurlencode($label).')'),
        );
    }

    /**
     * A plain decimal with no exponent and no trailing zeros ("53.5511", not
     * "5.35511E+1" or "53.5511000"), or null when it is no coordinate.
     */
    private static function coordinate(string|int|float|null $value, float $limit): ?string
    {
        if ($value === null || ! is_numeric($value)) {
            return null;
        }

        $number = (float) $value;

        if (! is_finite($number) || abs($number) > $limit) {
            return null;
        }

        $text = rtrim(rtrim(number_format($number, self::DECIMALS, '.', ''), '0'), '.');

        return $text === '-0' ? '0' : $text;
    }
}
