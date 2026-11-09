<?php

declare(strict_types=1);

/*
 * A one-connection fake Minecraft RCON server for the client's test (run as a
 * separate process: a socket server and client in one PHP process would wait
 * on each other). Usage: php rcon-server.php <password> <commands-file>.
 * Prints its port on the first stdout line, authenticates one client, appends
 * every command it receives to the file, answers each with an empty body.
 */
[, $password, $file] = $argv;

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
$name = stream_socket_get_name($server, false);
fwrite(STDOUT, substr((string) strrchr((string) $name, ':'), 1)."\n");
fflush(STDOUT);

$client = @stream_socket_accept($server, 10);

if ($client === false) {
    exit(1);
}

$read = function () use ($client): ?array {
    $head = fread($client, 4);

    if ($head === false || strlen($head) < 4) {
        return null;
    }

    $length = unpack('V', $head)[1];
    $payload = '';

    while (strlen($payload) < $length) {
        $chunk = fread($client, $length - strlen($payload));

        if ($chunk === false || $chunk === '') {
            return null;
        }

        $payload .= $chunk;
    }

    $parts = unpack('Vid/Vtype', $payload);

    return ['id' => $parts['id'], 'type' => $parts['type'], 'body' => rtrim(substr($payload, 8), "\0")];
};

$write = fn (int $id, int $type, string $body) => fwrite($client, pack('VVV', strlen($body) + 10, $id, $type).$body."\0\0");

while (($packet = $read()) !== null) {
    if ($packet['type'] === 3) {
        $write(0, 0, '');
        $write($packet['body'] === $password ? $packet['id'] : 0xFFFFFFFF, 2, '');

        continue;
    }

    file_put_contents($file, $packet['body']."\n", FILE_APPEND);
    $write($packet['id'], 0, '');
}
