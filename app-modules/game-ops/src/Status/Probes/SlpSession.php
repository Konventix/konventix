<?php

declare(strict_types=1);

namespace Konventix\GameOps\Status\Probes;

use Konventix\GameOps\Status\ProbeResult;
use RuntimeException;

/**
 * Minecraft Java "Server List Ping" over TCP (D-GOP-20): handshake into the
 * status state, status request, the JSON answer, then ping and pong for the
 * latency. Frames are length-prefixed with VarInts; the buffer is capped
 * (`MAX_BYTES`), so a server that keeps talking is cut off as invalid.
 *
 * Only the version name, the MOTD and the two player counts are read from the
 * JSON. The `players.sample` list (names and ids) is never looked at, let
 * alone kept (D-GOP-24). If the pong does not arrive in time the status
 * answer still stands, with the status round trip as latency.
 */
final class SlpSession extends ProbeSession
{
    /** The largest answer we buffer: the JSON may carry a favicon and a mod list. */
    public const int MAX_BYTES = 262_144;

    private const int STATE_CONNECTING = 0;

    private const int STATE_STATUS = 1;

    private const int STATE_PONG = 2;

    private int $state = self::STATE_CONNECTING;

    private string $buffer = '';

    private float $sentAt;

    private ?ProbeResult $status = null;

    private string $payload = '';

    public function __construct(private readonly string $host, private readonly int $port, string $ip)
    {
        $stream = @stream_socket_client('tcp://'.self::address($ip, $port), $errno, $error, 0, STREAM_CLIENT_ASYNC_CONNECT | STREAM_CLIENT_CONNECT);

        if ($stream === false) {
            $this->result = ProbeResult::failed(ProbeResult::FAILURE_REFUSED);

            return;
        }

        stream_set_blocking($stream, false);
        $this->stream = $stream;
    }

    public function wantsWrite(): bool
    {
        return $this->state === self::STATE_CONNECTING && $this->stream !== null;
    }

    public function writable(): void
    {
        if ($this->state !== self::STATE_CONNECTING || $this->stream === null) {
            return;
        }

        // An async connect reports "writable" for success and failure alike.
        if (@stream_socket_get_name($this->stream, true) === false) {
            $this->finish(ProbeResult::failed(ProbeResult::FAILURE_REFUSED));

            return;
        }

        $handshake = self::frame("\x00".self::varInt(47).self::varInt(strlen($this->host)).$this->host.pack('n', $this->port).self::varInt(1));
        $this->state = self::STATE_STATUS;
        $this->sentAt = self::nowMillis();
        @fwrite($this->stream, $handshake.self::frame("\x00"));
    }

    public function readable(): void
    {
        if ($this->stream === null || $this->state === self::STATE_CONNECTING) {
            return;
        }

        $chunk = @fread($this->stream, 8192);

        if ($chunk === false || ($chunk === '' && feof($this->stream))) {
            $this->finish($this->status ?? ProbeResult::failed(ProbeResult::FAILURE_REFUSED));

            return;
        }

        $this->buffer .= $chunk;

        if (strlen($this->buffer) > self::MAX_BYTES) {
            $this->finish(ProbeResult::failed(ProbeResult::FAILURE_INVALID));

            return;
        }

        try {
            $this->state === self::STATE_STATUS ? $this->readStatus() : $this->readPong();
        } catch (RuntimeException) {
            $this->finish($this->status ?? ProbeResult::failed(ProbeResult::FAILURE_INVALID));
        }
    }

    protected function onExpire(): ProbeResult
    {
        return $this->status ?? parent::onExpire();
    }

    private function readStatus(): void
    {
        $packet = $this->takeFrame();

        if ($packet === null) {
            return;
        }

        $reader = new ByteReader($packet);

        if ($this->varIntFrom($reader) !== 0x00) {
            throw new RuntimeException('Not a status answer.');
        }

        $length = $this->varIntFrom($reader);
        $json = $reader->bytes($length);

        $decoded = json_decode($json, true, 16);

        if (! is_array($decoded)) {
            throw new RuntimeException('The status is not JSON.');
        }

        $latency = self::millisSince($this->sentAt);
        $players = is_array($decoded['players'] ?? null) ? $decoded['players'] : [];
        $versionName = is_array($decoded['version'] ?? null) ? ($decoded['version']['name'] ?? null) : null;

        // `players.sample` is deliberately never read.
        $this->status = new ProbeResult(
            online: true,
            players: self::count($players['online'] ?? null),
            maxPlayers: self::count($players['max'] ?? null),
            version: is_string($versionName) ? Text::clean($versionName, 32) : null,
            name: Text::clean(self::flatten($decoded['description'] ?? '')),
            latencyMs: $latency,
        );

        $this->payload = random_bytes(8);
        $this->state = self::STATE_PONG;
        $this->buffer = '';
        $this->sentAt = self::nowMillis();

        if (@fwrite($this->stream, self::frame("\x01".$this->payload)) === false) {
            $this->finish($this->status);
        }
    }

    private function readPong(): void
    {
        $packet = $this->takeFrame();

        if ($packet === null) {
            return;
        }

        if (strlen($packet) !== 9 || $packet[0] !== "\x01" || substr($packet, 1) !== $this->payload) {
            throw new RuntimeException('Not our pong.');
        }

        $status = $this->status ?? throw new RuntimeException('Pong without status.');

        $this->finish(new ProbeResult(
            online: true,
            players: $status->players,
            maxPlayers: $status->maxPlayers,
            version: $status->version,
            name: $status->name,
            latencyMs: self::millisSince($this->sentAt),
        ));
    }

    /**
     * The next complete frame's payload, or null while it is still arriving.
     */
    private function takeFrame(): ?string
    {
        $length = 0;
        $shift = 0;
        $position = 0;

        while (true) {
            if ($position >= strlen($this->buffer)) {
                return null;
            }

            $byte = ord($this->buffer[$position++]);
            $length |= ($byte & 0x7F) << $shift;
            $shift += 7;

            if (($byte & 0x80) === 0) {
                break;
            }

            if ($shift > 28) {
                throw new RuntimeException('VarInt too long.');
            }
        }

        if ($length < 1 || $length > self::MAX_BYTES) {
            throw new RuntimeException('Frame length out of bounds.');
        }

        if (strlen($this->buffer) < $position + $length) {
            return null;
        }

        return substr($this->buffer, $position, $length);
    }

    private function varIntFrom(ByteReader $reader): int
    {
        $value = 0;

        for ($shift = 0; $shift <= 28; $shift += 7) {
            $byte = $reader->byte();
            $value |= ($byte & 0x7F) << $shift;

            if (($byte & 0x80) === 0) {
                return $value;
            }
        }

        throw new RuntimeException('VarInt too long.');
    }

    private static function varInt(int $value): string
    {
        $out = '';
        $value &= 0xFFFFFFFF;

        do {
            $byte = $value & 0x7F;
            $value >>= 7;
            $out .= chr($value !== 0 ? $byte | 0x80 : $byte);
        } while ($value !== 0);

        return $out;
    }

    private static function frame(string $payload): string
    {
        return self::varInt(strlen($payload)).$payload;
    }

    private static function count(mixed $value): ?int
    {
        return is_int($value) && $value >= 0 && $value <= 1_000_000 ? $value : null;
    }

    /**
     * A chat component as plain text: a string, or `text` followed by the
     * `extra` components, recursively and depth-bounded.
     */
    private static function flatten(mixed $component, int $depth = 0): string
    {
        if (is_string($component)) {
            return $component;
        }

        if (! is_array($component) || $depth > 8) {
            return '';
        }

        $text = is_string($component['text'] ?? null) ? $component['text'] : '';

        foreach (is_array($component['extra'] ?? null) ? array_slice($component['extra'], 0, 64) : [] as $extra) {
            $text .= self::flatten($extra, $depth + 1);
        }

        // A bare list is a component too ([{"text":..},..]).
        if (array_is_list($component)) {
            foreach (array_slice($component, 0, 64) as $part) {
                $text .= self::flatten($part, $depth + 1);
            }
        }

        return $text;
    }
}
