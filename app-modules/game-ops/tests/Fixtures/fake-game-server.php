<?php

declare(strict_types=1);

/*
 * A throwaway game server for the status probe tests: one process, one
 * socket on 127.0.0.1 and a random port, printed on the first stdout line.
 * Dies by itself after 15 seconds, so a test that forgets to kill it leaves
 * nothing behind. Usage: php fake-game-server.php <udp|tcp> <mode>
 */

[$script, $transport, $mode] = $argv + [null, 'udp', 'silent'];

set_time_limit(15);

$server = stream_socket_server($transport.'://127.0.0.1:0', $errno, $error, $transport === 'udp' ? STREAM_SERVER_BIND : STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
$port = (int) substr(strrchr((string) stream_socket_get_name($server, false), ':'), 1);
fwrite(STDOUT, $port."\n");
fflush(STDOUT);

$deadline = microtime(true) + 14;

function varint(int $value): string
{
    $out = '';
    do {
        $byte = $value & 0x7F;
        $value >>= 7;
        $out .= chr($value ? $byte | 0x80 : $byte);
    } while ($value);

    return $out;
}

function frame(string $payload): string
{
    return varint(strlen($payload)).$payload;
}

if ($transport === 'udp') {
    $request = "\xFF\xFF\xFF\xFFTSource Engine Query\0";
    $info = "\xFF\xFF\xFF\xFF\x49\x11"."Test Cup #1\0de_mirage\0csgo\0Counter-Strike 2\0".pack('v', 730)."\x07\x0A\x02dl\x00\x01"."1.40.0.5\0";

    while (microtime(true) < $deadline) {
        $read = [$server];
        $write = $except = null;
        if (stream_select($read, $write, $except, 0, 200000) < 1) {
            continue;
        }
        $packet = stream_socket_recvfrom($server, 1500, 0, $peer);

        switch ($mode) {
            case 'a2s':
                stream_socket_sendto($server, $info, 0, $peer);
                break;
            case 'a2s-challenge':
                if ($packet === $request) {
                    stream_socket_sendto($server, "\xFF\xFF\xFF\xFF\x41\x01\x02\x03\x04", 0, $peer);
                } elseif ($packet === $request."\x01\x02\x03\x04") {
                    stream_socket_sendto($server, $info, 0, $peer);
                }
                break;
            case 'a2s-challenge-loop':
                stream_socket_sendto($server, "\xFF\xFF\xFF\xFF\x41\x01\x02\x03\x04", 0, $peer);
                break;
            case 'garbage':
                stream_socket_sendto($server, 'definitely not source', 0, $peer);
                break;
            case 'split':
                stream_socket_sendto($server, "\xFE\xFF\xFF\xFF\x00\x00\x00\x00", 0, $peer);
                break;
            case 'truncated':
                stream_socket_sendto($server, substr($info, 0, 20), 0, $peer);
                break;
            default: // silent
        }
    }

    exit(0);
}

// TCP
while (microtime(true) < $deadline) {
    $read = [$server];
    $write = $except = null;
    if (stream_select($read, $write, $except, 0, 200000) < 1) {
        continue;
    }
    $client = stream_socket_accept($server, 1);
    if ($client === false) {
        continue;
    }

    if ($mode === 'silent') {
        sleep(10);
        exit(0);
    }

    stream_set_timeout($client, 3);
    // handshake frame + status request frame
    $first = fread($client, 4096);

    $status = json_encode([
        'version' => ['name' => 'Paper 1.21.4', 'protocol' => 769],
        'players' => ['max' => 40, 'online' => 7, 'sample' => [['name' => 'SecretSteve', 'id' => '00000000-0000-0000-0000-000000000001']]],
        'description' => ['text' => 'LAN ', 'extra' => [['text' => 'Survival', 'color' => 'gold']]],
    ]);

    switch ($mode) {
        case 'slp':
        case 'slp-nopong':
            fwrite($client, frame("\x00".varint(strlen($status)).$status));
            if ($mode === 'slp') {
                $ping = fread($client, 4096);
                fwrite($client, frame("\x01".substr($ping, -8)));
            } else {
                sleep(10);
            }
            break;
        case 'slp-legacy-motd':
            $status = json_encode(['version' => ['name' => '1.8'], 'players' => ['max' => 10, 'online' => 1], 'description' => '§aHello §lworld']);
            fwrite($client, frame("\x00".varint(strlen($status)).$status));
            $ping = fread($client, 4096);
            fwrite($client, frame("\x01".substr($ping, -8)));
            break;
        case 'slp-garbage':
            fwrite($client, "\x00\x00\x00");
            sleep(2);
            break;
        case 'slp-notjson':
            fwrite($client, frame("\x00".varint(5).'hello'));
            sleep(2);
            break;
        case 'slp-huge':
            fwrite($client, varint(400000));
            $chunk = str_repeat('a', 65536);
            for ($i = 0; $i < 10; $i++) {
                if (@fwrite($client, $chunk) === false) {
                    break;
                }
            }
            sleep(2);
            break;
        case 'slp-close':
            break;
    }

    fclose($client);
    exit(0);
}
