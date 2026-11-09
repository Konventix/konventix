<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers\Rcon;

/**
 * A minimal Source RCON client (the protocol Minecraft's RCON also speaks):
 * connect, authenticate, run one command, hang up. Packets are little-endian
 * `length | id | type | body NUL NUL`; type 3 authenticates, type 2 runs a
 * command, and a failed authentication answers with id -1.
 *
 * Built for one `tellraw` per connection (the relay job is rate limited and
 * lines are rare), so there is no connection reuse. Every wait is bounded by
 * `$timeout`: a dead server costs one timeout, never a hanging worker. Throws
 * `RconFailed` with a fixed message, never the command or the password (a
 * command carries somebody's words).
 */
final class SourceRconClient implements RconClient
{
    private const int TYPE_COMMAND = 2;

    private const int TYPE_AUTH = 3;

    /** Minecraft refuses a request over 1446 bytes; the Source limit is 4096. */
    private const int MAX_BODY = 1400;

    public function __construct(private readonly float $timeout = 3.0) {}

    public function run(string $host, int $port, string $password, string $command): string
    {
        if (strlen($command) > self::MAX_BODY) {
            throw new RconFailed('RCON command too long.');
        }

        $errno = 0;
        $error = '';
        $socket = @stream_socket_client('tcp://'.(str_contains($host, ':') && ! str_starts_with($host, '[') ? '['.$host.']' : $host).':'.$port, $errno, $error, $this->timeout);

        if ($socket === false) {
            throw new RconFailed('RCON connection failed.');
        }

        try {
            stream_set_timeout($socket, (int) ceil($this->timeout));

            $this->send($socket, 1, self::TYPE_AUTH, $password);

            // Some servers answer an empty RESPONSE_VALUE before the auth
            // answer; skip until the auth response (type 2) shows up.
            do {
                $reply = $this->receive($socket);
            } while ($reply['type'] !== self::TYPE_COMMAND);

            if ($reply['id'] === -1) {
                throw new RconFailed('RCON password refused.');
            }

            $this->send($socket, 2, self::TYPE_COMMAND, $command);

            return $this->receive($socket)['body'];
        } finally {
            fclose($socket);
        }
    }

    /**
     * @param  resource  $socket
     */
    private function send($socket, int $id, int $type, string $body): void
    {
        $packet = pack('VVV', strlen($body) + 10, $id, $type).$body."\0\0";

        if (@fwrite($socket, $packet) !== strlen($packet)) {
            throw new RconFailed('RCON write failed.');
        }
    }

    /**
     * @param  resource  $socket
     * @return array{id: int, type: int, body: string}
     */
    private function receive($socket): array
    {
        $length = unpack('V', $this->read($socket, 4));

        if ($length === false || $length[1] < 10 || $length[1] > 4106) {
            throw new RconFailed('RCON answer malformed.');
        }

        $payload = $this->read($socket, $length[1]);
        $head = unpack('Vid/Vtype', $payload);

        if ($head === false) {
            throw new RconFailed('RCON answer malformed.');
        }

        return [
            'id' => $head['id'] >= 2 ** 31 ? $head['id'] - 2 ** 32 : $head['id'],
            'type' => $head['type'],
            'body' => rtrim(substr($payload, 8), "\0"),
        ];
    }

    /**
     * @param  resource  $socket
     */
    private function read($socket, int $bytes): string
    {
        $data = '';

        while (strlen($data) < $bytes) {
            $chunk = @fread($socket, max(1, $bytes - strlen($data)));

            if ($chunk === false || $chunk === '') {
                throw new RconFailed('RCON read failed.');
            }

            $data .= $chunk;
        }

        return $data;
    }
}
