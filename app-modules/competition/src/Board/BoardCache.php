<?php

declare(strict_types=1);

namespace Konventix\Competition\Board;

use Illuminate\Support\Facades\Cache;
use Konventix\Competition\Data\BoardData;

/**
 * The board per event and box size, remembered for five minutes (board
 * design §6, D-CMP-32, ruling 10): stalled, due and slack move with the
 * clock, so even an event nobody touches is rebuilt at least that often.
 * `RefreshBoard` forgets every box of an event at once.
 */
final class BoardCache
{
    public const int TTL_SECONDS = 300;

    /** @var list<int> */
    public const array BOXES = [15, 30, 60];

    public static function key(string $eventId, int $boxMinutes): string
    {
        return "competition:board:{$eventId}:{$boxMinutes}";
    }

    public static function box(mixed $requested): int
    {
        $box = (int) $requested;

        return in_array($box, self::BOXES, true) ? $box : 30;
    }

    public function remember(string $brandId, string $eventId, int $boxMinutes): BoardData
    {
        return Cache::remember(
            self::key($eventId, $boxMinutes),
            self::TTL_SECONDS,
            static fn (): BoardData => app(BoardProjection::class)->for($brandId, $eventId, $boxMinutes),
        );
    }

    public function peek(string $eventId, int $boxMinutes = 30): ?BoardData
    {
        $cached = Cache::get(self::key($eventId, $boxMinutes));

        return $cached instanceof BoardData ? $cached : null;
    }

    public function forget(string $eventId): void
    {
        foreach (self::BOXES as $box) {
            Cache::forget(self::key($eventId, $box));
        }
    }
}
