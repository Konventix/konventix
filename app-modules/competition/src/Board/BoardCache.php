<?php

declare(strict_types=1);

namespace Konventix\Competition\Board;

use Illuminate\Support\Facades\Cache;
use Konventix\Competition\Data\BoardData;
use Konventix\Competition\Enums\BlockStatus;
use Konventix\Competition\Enums\CompetitionStatus;

/**
 * The board per event and box size, remembered for five minutes (board
 * design §6, D-CMP-32, ruling 10): stalled, due and slack move with the
 * clock, so even an event nobody touches is rebuilt at least that often.
 * `RefreshBoard` forgets every box of an event at once.
 *
 * Ruling P2: the per-event gauge snapshot (`gaugeKey()`) lives under its own
 * key prefix on purpose, so `forget()` — and therefore every `RefreshBoard`
 * trigger — never touches it. It is written only by `competition:board-tick`
 * and kept a little past its five-minute interval, so a scrape between ticks
 * still finds Task 32's gauges' last reading instead of nothing.
 */
final class BoardCache
{
    public const int TTL_SECONDS = 300;

    public const int GAUGE_TTL_SECONDS = 900;

    /** @var list<int> */
    public const array BOXES = [15, 30, 60];

    /**
     * Bumped whenever `BoardData` gains or changes a field: a projection
     * cached by the previous release lacks it, and unserializing that into
     * the new class would read an incomplete board for up to `TTL_SECONDS`
     * after a rollout (#375). The prefix stays `competition:board:`, which
     * the GDPR forget and its test match on.
     */
    public const string KEY_VERSION = 'v2';

    public static function key(string $eventId, int $boxMinutes): string
    {
        return 'competition:board:'.self::KEY_VERSION.":{$eventId}:{$boxMinutes}";
    }

    public static function gaugeKey(string $eventId): string
    {
        return "competition:board-gauges:{$eventId}";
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

    /**
     * Ruling P2: exactly what Task 32's gauges will read — a running
     * competition's slack minutes by slug, and the event's count of stalled
     * blocks across every competition, whatever their status.
     */
    public function rememberGaugeSnapshot(string $eventId, string $brandId, BoardData $board): void
    {
        $slackMinutes = [];
        $stalledStages = 0;

        foreach ($board->rows as $row) {
            if ($row->status === CompetitionStatus::Running && $row->slackMinutes !== null) {
                $slackMinutes[$row->slug] = $row->slackMinutes;
            }

            foreach ($row->blocks as $block) {
                if ($block->status === BlockStatus::Stalled) {
                    $stalledStages++;
                }
            }
        }

        Cache::put(self::gaugeKey($eventId), [
            'brand_id' => $brandId,
            'slack_minutes' => $slackMinutes,
            'stalled_stages' => $stalledStages,
        ], self::GAUGE_TTL_SECONDS);
    }

    /**
     * @return array<string, mixed>|null shape: `brand_id` (string), `slack_minutes` (`array<string, int>`), `stalled_stages` (int)
     */
    public function gaugeSnapshot(string $eventId): ?array
    {
        $snapshot = Cache::get(self::gaugeKey($eventId));

        return is_array($snapshot) ? $snapshot : null;
    }
}
