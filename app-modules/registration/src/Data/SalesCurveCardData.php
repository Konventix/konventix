<?php

declare(strict_types=1);

namespace Konventix\Registration\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The "Verkaufskurve" card's answer (#514, step-2 addendum §4). `brandPicked`
 * false: the selection is not one brand, the card asks for one. `days` are
 * the days before the start day, from the furthest down to 0 (at most
 * `MAX_DAYS`; earlier sales fold into the first point). `next` null: the
 * brand has no upcoming event.
 */
#[TypeScript]
final class SalesCurveCardData extends Data
{
    public const int MAX_DAYS = 365;

    /**
     * @param  array<int, int>  $days
     */
    public function __construct(
        public readonly bool $brandPicked,
        public readonly string $timezone,
        /** @var array<int, int> */
        public readonly array $days,
        public readonly ?SalesCurveEventData $next,
        public readonly ?SalesCurveEventData $previous,
    ) {}

    public static function noBrandPicked(string $timezone): self
    {
        return new self(brandPicked: false, timezone: $timezone, days: [], next: null, previous: null);
    }

    /**
     * @param  array{daysToStart: int, next: array{eventId: string, eventName: string, perDay: array<int, int>}|null, previous: array{eventId: string, eventName: string, perDay: array<int, int>}|null}  $curves  SalesCurves::forBrand()
     */
    public static function of(string $timezone, array $curves): self
    {
        $next = $curves['next'];

        if ($next === null) {
            return new self(brandPicked: true, timezone: $timezone, days: [], next: null, previous: null);
        }

        $previous = $curves['previous'];
        $daysToStart = $curves['daysToStart'];
        $horizon = min(self::MAX_DAYS, max([
            $daysToStart,
            ...array_keys($next['perDay']),
            ...array_keys($previous['perDay'] ?? []),
        ]));

        return new self(
            brandPicked: true,
            timezone: $timezone,
            days: range($horizon, 0),
            next: self::curveOf($next, $horizon, min($daysToStart, $horizon)),
            previous: $previous === null ? null : self::curveOf($previous, $horizon, 0),
        );
    }

    /**
     * The cumulative units from day `$horizon` down to day `$until`; units
     * sold before the horizon start the first value.
     *
     * @param  array{eventId: string, eventName: string, perDay: array<int, int>}  $curve
     */
    private static function curveOf(array $curve, int $horizon, int $until): SalesCurveEventData
    {
        $total = 0;

        foreach ($curve['perDay'] as $day => $units) {
            if ($day > $horizon) {
                $total += $units;
            }
        }

        $cumulative = [];

        for ($day = $horizon; $day >= $until; $day--) {
            $total += $curve['perDay'][$day] ?? 0;
            $cumulative[] = $total;
        }

        return new SalesCurveEventData($curve['eventId'], $curve['eventName'], $total, $cumulative);
    }
}
