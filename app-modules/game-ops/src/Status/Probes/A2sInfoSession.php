<?php

declare(strict_types=1);

namespace Konventix\GameOps\Status\Probes;

use Konventix\GameOps\Status\ProbeResult;
use RuntimeException;

/**
 * Source A2S_INFO over UDP (D-GOP-20), for CS2. Since late 2020 a server
 * answers the first request with a challenge (`S2C_CHALLENGE`, 0x41) that
 * the request must be sent again with; an older server answers at once. The
 * latency is the round trip of the request that got the answer. Split
 * packets (header -2) and anything but the Source answer (0x49) are invalid:
 * an INFO answer is far below one datagram, and the cap on the read is one
 * datagram buffer.
 */
final class A2sInfoSession extends ProbeSession
{
    private const string REQUEST = "\xFF\xFF\xFF\xFFTSource Engine Query\0";

    private const int MAX_DATAGRAM = 1500;

    private bool $challenged = false;

    private float $sentAt;

    public function __construct(string $ip, int $port)
    {
        $stream = @stream_socket_client('udp://'.self::address($ip, $port), $errno, $error, 0);

        if ($stream === false) {
            $this->result = ProbeResult::failed(ProbeResult::FAILURE_REFUSED);

            return;
        }

        stream_set_blocking($stream, false);
        $this->stream = $stream;
        $this->send(self::REQUEST);
    }

    public function readable(): void
    {
        if ($this->stream === null) {
            return;
        }

        $data = @stream_socket_recvfrom($this->stream, self::MAX_DATAGRAM);

        if ($data === false || $data === '') {
            // A connected UDP socket reports an ICMP "port unreachable" as a
            // failed read: nothing listens there.
            $this->finish(ProbeResult::failed(ProbeResult::FAILURE_REFUSED));

            return;
        }

        try {
            $this->parse($data);
        } catch (RuntimeException) {
            $this->finish(ProbeResult::failed(ProbeResult::FAILURE_INVALID));
        }
    }

    private function send(string $packet): void
    {
        $this->sentAt = self::nowMillis();

        if ($this->stream === null || @fwrite($this->stream, $packet) === false) {
            $this->finish(ProbeResult::failed(ProbeResult::FAILURE_REFUSED));
        }
    }

    private function parse(string $data): void
    {
        $reader = new ByteReader($data);

        if ($reader->byte() !== 0xFF || $reader->byte() !== 0xFF || $reader->byte() !== 0xFF || $reader->byte() !== 0xFF) {
            throw new RuntimeException('Not a single-packet answer.');
        }

        $type = $reader->byte();

        if ($type === 0x41) {
            if ($this->challenged) {
                throw new RuntimeException('A second challenge.');
            }

            $challenge = $reader->bytes(4);
            $this->challenged = true;
            $this->send(self::REQUEST.$challenge);

            return;
        }

        if ($type !== 0x49) {
            throw new RuntimeException('Not an INFO answer.');
        }

        $latency = self::millisSince($this->sentAt);

        $reader->byte(); // protocol
        $name = $reader->cString();
        $map = $reader->cString();
        $reader->cString(); // folder
        $reader->cString(); // game
        $reader->shortLe(); // app id
        $players = $reader->byte();
        $max = $reader->byte();
        $reader->byte(); // bots, not stored
        $reader->byte(); // type
        $reader->byte(); // environment
        $reader->byte(); // visibility
        $reader->byte(); // VAC
        $version = $reader->cString();

        $this->finish(new ProbeResult(
            online: true,
            players: $players,
            maxPlayers: $max,
            map: Text::clean($map, 64),
            version: Text::clean($version, 32),
            name: Text::clean($name),
            latencyMs: $latency,
        ));
    }
}
