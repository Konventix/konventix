<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Competition\Enums\GrandPrixLobbyDraw;
use Konventix\Competition\Enums\GrandPrixLobbyMode;
use Konventix\Competition\Enums\GrandPrixResultUnit;
use Spatie\LaravelData\Data;

/**
 * A Grand Prix stage's ruleset (D-CMP-52..55, ADR-0097).
 *
 * Typed like `LeaderboardSettings` (ADR-0009) and stored in the same
 * `competition_stages.settings` column under snake_case keys, read key by key
 * with a default each so a stage that was switched from another format stays
 * readable.
 *
 * - `lobbySize` n (2..16): drivers per race; the field is cut into
 *   `ceil(field / n)` lobbies of at most n, sizes differing by at most one.
 * - `races` R: races per stage, or cups when the unit is `cup_points`.
 * - `pointsTable`: points by finishing place, index 0 is first. A place
 *   beyond the table scores 0 (D-CMP-53); the default is linear, n .. 1.
 * - `advancePerLobby` k and `advanceFill` a (D-CMP-55): the best k of each
 *   lobby advance, topped up with the best a of the rest. Reshuffled stages
 *   have no fixed lobbies, so there the overall table decides: the best
 *   `k × lobbies + a`.
 * - `tieOrder`: the organizers' ruling on a tie the table cannot break
 *   (`DecideStageTie`); the last tiebreaker, never an entrant-id coin toss.
 */
final class GrandPrixSettings extends Data
{
    public const int MIN_LOBBY = 2;

    public const int MAX_LOBBY = 16;

    public const int MAX_RACES = 64;

    /** Mario Kart 8 Deluxe's cup points for a 12-driver lobby. */
    public const array PRESET_MARIO_KART_8 = [15, 12, 10, 9, 8, 7, 6, 5, 4, 3, 2, 1];

    /** Formula 1's points for the top ten since 2010. */
    public const array PRESET_F1 = [25, 18, 15, 12, 10, 8, 6, 4, 2, 1];

    /**
     * @param  list<int>  $pointsTable
     * @param  list<string>  $tieOrder
     */
    public function __construct(
        public readonly int $lobbySize = 4,
        public readonly int $races = 4,
        public readonly GrandPrixResultUnit $resultUnit = GrandPrixResultUnit::Placement,
        public readonly GrandPrixLobbyMode $lobbyMode = GrandPrixLobbyMode::Fixed,
        public readonly GrandPrixLobbyDraw $lobbyDraw = GrandPrixLobbyDraw::Seeded,
        public readonly array $pointsTable = [],
        public readonly ?string $pointsPreset = null,
        public readonly int $advancePerLobby = 0,
        public readonly int $advanceFill = 0,
        public readonly array $tieOrder = [],
    ) {}

    /**
     * Read a stage's `settings` column. `of*` rather than `from*`: laravel-data
     * treats every public static `from*` as a magic creation method
     * (.ai/rules/data.md).
     *
     * @param  array<string, mixed>|null  $settings
     */
    public static function ofStageSettings(?array $settings): self
    {
        $settings ??= [];

        $lobbySize = self::int($settings['lobby_size'] ?? null, 4, self::MIN_LOBBY, self::MAX_LOBBY);
        $unit = $settings['result_unit'] ?? null;
        $mode = $settings['lobby_mode'] ?? null;
        $draw = $settings['lobby_draw'] ?? null;
        $table = $settings['points_table'] ?? null;
        $tieOrder = $settings['tie_order'] ?? null;
        $preset = $settings['points_preset'] ?? null;

        return new self(
            lobbySize: $lobbySize,
            races: self::int($settings['races'] ?? null, 4, 1, self::MAX_RACES),
            resultUnit: (is_string($unit) ? GrandPrixResultUnit::tryFrom($unit) : null) ?? GrandPrixResultUnit::Placement,
            lobbyMode: (is_string($mode) ? GrandPrixLobbyMode::tryFrom($mode) : null) ?? GrandPrixLobbyMode::Fixed,
            lobbyDraw: (is_string($draw) ? GrandPrixLobbyDraw::tryFrom($draw) : null) ?? GrandPrixLobbyDraw::Seeded,
            pointsTable: is_array($table) && $table !== []
                ? array_values(array_map(static fn (mixed $points): int => is_numeric($points) ? max(0, (int) $points) : 0, $table))
                : self::linear($lobbySize),
            pointsPreset: is_string($preset) ? $preset : null,
            advancePerLobby: self::int($settings['advance_per_lobby'] ?? null, 0, 0, self::MAX_LOBBY),
            advanceFill: self::int($settings['advance_fill'] ?? null, 0, 0, 4096),
            tieOrder: is_array($tieOrder) ? array_values(array_map(strval(...), array_filter($tieOrder, is_string(...)))) : [],
        );
    }

    /**
     * The shape this writes back into `competition_stages.settings`.
     *
     * @return array<string, mixed>
     */
    public function toStageSettings(): array
    {
        return [
            'lobby_size' => $this->lobbySize,
            'races' => $this->races,
            'result_unit' => $this->resultUnit->value,
            'lobby_mode' => $this->lobbyMode->value,
            'lobby_draw' => $this->lobbyDraw->value,
            'points_table' => $this->pointsTable,
            'points_preset' => $this->pointsPreset,
            'advance_per_lobby' => $this->advancePerLobby,
            'advance_fill' => $this->advanceFill,
            'tie_order' => $this->tieOrder,
        ];
    }

    /**
     * Points for a finishing place (1 = first); a place beyond the table, and
     * a driver who did not finish, score nothing (D-CMP-53).
     */
    public function pointsFor(?int $place): int
    {
        return $place === null ? 0 : ($this->pointsTable[$place - 1] ?? 0);
    }

    public function isFixed(): bool
    {
        return $this->lobbyMode === GrandPrixLobbyMode::Fixed;
    }

    public function scoresPlacements(): bool
    {
        return $this->resultUnit === GrandPrixResultUnit::Placement;
    }

    /**
     * How many lobbies a field of this size fills.
     */
    public function lobbyCount(int $field): int
    {
        return max(1, (int) ceil($field / $this->lobbySize));
    }

    /**
     * How many drivers the stage hands on from a field of this size (D-CMP-55).
     */
    public function advanceCount(int $field): int
    {
        return min($field, $this->advancePerLobby * $this->lobbyCount($field) + $this->advanceFill);
    }

    /**
     * @return list<int> n .. 1
     */
    public static function linear(int $lobbySize): array
    {
        return range($lobbySize, 1);
    }

    /**
     * A named points table (D-CMP-53's templates). Unknown names fall back to linear.
     *
     * @return list<int>
     */
    public static function preset(string $name, int $lobbySize): array
    {
        return match ($name) {
            'mario_kart_8' => self::PRESET_MARIO_KART_8,
            'f1' => self::PRESET_F1,
            default => self::linear($lobbySize),
        };
    }

    /**
     * What is wrong with a stage's settings, as `settings.<key> => message`.
     * Empty when the stage is configurable.
     *
     * @param  array<string, mixed>|null  $settings
     * @return array<string, string>
     */
    public static function errors(?array $settings): array
    {
        $settings ??= [];
        $errors = [];

        $lobbySize = $settings['lobby_size'] ?? 4;

        if (! is_int($lobbySize) || $lobbySize < self::MIN_LOBBY || $lobbySize > self::MAX_LOBBY) {
            $errors['settings.lobby_size'] = __('A lobby has from :min to :max drivers.', ['min' => self::MIN_LOBBY, 'max' => self::MAX_LOBBY]);
            $lobbySize = 4;
        }

        $races = $settings['races'] ?? 4;

        if (! is_int($races) || $races < 1 || $races > self::MAX_RACES) {
            $errors['settings.races'] = __('A stage has from 1 to :max races.', ['max' => self::MAX_RACES]);
        }

        $unit = $settings['result_unit'] ?? GrandPrixResultUnit::Placement->value;

        if (! is_string($unit) || GrandPrixResultUnit::tryFrom($unit) === null) {
            $errors['settings.result_unit'] = __('Choose how results are reported.');
        }

        $mode = $settings['lobby_mode'] ?? GrandPrixLobbyMode::Fixed->value;
        $mode = is_string($mode) ? GrandPrixLobbyMode::tryFrom($mode) : null;

        if ($mode === null) {
            $errors['settings.lobby_mode'] = __('Choose how lobbies are formed.');
        }

        $draw = $settings['lobby_draw'] ?? GrandPrixLobbyDraw::Seeded->value;
        $draw = is_string($draw) ? GrandPrixLobbyDraw::tryFrom($draw) : null;

        if ($draw === null) {
            $errors['settings.lobby_draw'] = __('Choose how lobbies are drawn.');
        } elseif ($draw === GrandPrixLobbyDraw::Standings && $mode === GrandPrixLobbyMode::Fixed) {
            $errors['settings.lobby_draw'] = __('Lobbies by standings need a stage that reshuffles for every race.');
        }

        if ($mode === GrandPrixLobbyMode::Reshuffled && $draw === GrandPrixLobbyDraw::Seeded) {
            $errors['settings.lobby_draw'] = __('A stage that reshuffles for every race draws at random or by standings.');
        }

        $table = $settings['points_table'] ?? null;

        if ($table !== null) {
            $valid = is_array($table) && $table !== [] && count($table) <= self::MAX_LOBBY;

            foreach ($valid ? $table : [] as $points) {
                $valid = $valid && is_int($points) && $points >= 0 && $points <= 1000;
            }

            if (! $valid) {
                $errors['settings.points_table'] = __('The points table lists up to :max whole numbers, first place first.', ['max' => self::MAX_LOBBY]);
            }
        }

        $perLobby = $settings['advance_per_lobby'] ?? 0;

        if (! is_int($perLobby) || $perLobby < 0 || $perLobby >= $lobbySize) {
            $errors['settings.advance_per_lobby'] = __('Fewer drivers advance from a lobby than it holds.');
        }

        $fill = $settings['advance_fill'] ?? 0;

        if (! is_int($fill) || $fill < 0 || $fill > 4096) {
            $errors['settings.advance_fill'] = __('The number of fill-ups is a whole number from 0.');
        }

        return $errors;
    }

    private static function int(mixed $value, int $default, int $min, int $max): int
    {
        return is_numeric($value) ? min($max, max($min, (int) $value)) : $default;
    }
}
