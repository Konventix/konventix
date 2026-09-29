<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Estimation;

/**
 * One round of a stage as the board plans it (board design §5.1, ruling 4
 * of the board plan). `key` is `"<bracket>|<round>"` with every `group-*`
 * bracket collapsed into `group` — a group stage plays round n of every
 * group at once — and is what plan overrides and `MatchFact`s are keyed by.
 * `brackets` keeps the stored brackets so "Apply plan to round" can run
 * `ScheduleRound` once per bracket. `wave` orders rounds in time; rounds of
 * one wave run side by side.
 */
final readonly class RoundShape
{
    /**
     * @param  list<string|null>  $brackets
     */
    public function __construct(
        public string $key,
        public ?string $bracket,
        public array $brackets,
        public int $round,
        public int $wave,
        public int $matchCount,
        public int $distanceFromFinal,
    ) {}

    public static function keyFor(?string $bracket, int $round): string
    {
        return (self::displayBracket($bracket) ?? '').'|'.$round;
    }

    public static function displayBracket(?string $bracket): ?string
    {
        return $bracket !== null && str_starts_with($bracket, 'group-') ? 'group' : $bracket;
    }
}
