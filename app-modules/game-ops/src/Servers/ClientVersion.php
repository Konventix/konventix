<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers;

use Konventix\GameOps\Enums\ClientVersionMode;
use Konventix\GameOps\Enums\ServerKind;

/**
 * The client version players need for one server (D-GOP-26, #760), in the one
 * place that works it out: the server's override, else its game's setting,
 * else "latest". Latest is the default and an explicit choice, and it is
 * invisible to players: only a specific version is ever shown to them.
 * Every consumer (the player page, the console list, the API) reads
 * `specific()`, which is null for latest.
 */
final readonly class ClientVersion
{
    /** What the forms and the API accept: short, a plain version label. */
    public const string PATTERN = '/^[0-9A-Za-z][0-9A-Za-z.\-+ ]{0,31}$/';

    private function __construct(private ?string $specific) {}

    public static function latest(): self
    {
        return new self(null);
    }

    /**
     * @param  ?string  $own  the server's own text (read only for `Specific`)
     * @param  ?string  $game  the game's setting; null is latest
     */
    public static function resolve(ClientVersionMode $mode, ?string $own, ?string $game): self
    {
        $text = match ($mode) {
            ClientVersionMode::Specific => $own,
            ClientVersionMode::Latest => null,
            ClientVersionMode::Game => $game,
        };

        return new self(self::clean($text));
    }

    /** A game's own setting, as a server without an override of its own gets it. */
    public static function ofGame(?string $game): self
    {
        return new self(self::clean($game));
    }

    /** The specific version, or null for latest. */
    public function specific(): ?string
    {
        return $this->specific;
    }

    public function isLatest(): bool
    {
        return $this->specific === null;
    }

    /**
     * Whether the version the server reports ("Paper 26.3") is not the one
     * players need. Only Minecraft is compared: A2S reports a build, not a
     * client version. Nothing is flagged for latest, when the server has not
     * answered, or when either side carries no dotted number. A hotfix of the
     * same line (26.3 against 26.3.1) is no mismatch.
     */
    public function mismatches(ServerKind $kind, ?string $reported): bool
    {
        if ($kind !== ServerKind::MinecraftJava || $this->specific === null) {
            return false;
        }

        $wanted = self::number($this->specific);
        $seen = self::number($reported);

        if ($wanted === null || $seen === null) {
            return false;
        }

        return $wanted !== $seen
            && ! str_starts_with($seen.'.', $wanted.'.')
            && ! str_starts_with($wanted.'.', $seen.'.');
    }

    /** The first dotted number in a version text ("Paper 26.3" gives "26.3"). */
    public static function number(?string $text): ?string
    {
        return $text !== null && preg_match('/\d+(?:\.\d+)+/', $text, $found) === 1 ? $found[0] : null;
    }

    private static function clean(?string $text): ?string
    {
        $text = $text === null ? '' : trim($text);

        return $text === '' ? null : $text;
    }
}
