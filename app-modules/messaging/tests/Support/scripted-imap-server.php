<?php

declare(strict_types=1);

/**
 * A one-connection, plain-text IMAP server that replays canned answers, for
 * BounceInboxAdapterTest (#562). Usage: php scripted-imap-server.php
 * <capabilities> <command-log-file>. Prints its port on stdout, serves one
 * client, appends every command line it receives to the log. The made-up
 * capability `X-PADDED-DAY` switches the FETCH answer to a space-padded
 * single-digit INTERNALDATE day.
 */
[, $capabilities, $logFile] = $argv;

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
fwrite(STDOUT, substr(strrchr((string) stream_socket_get_name($server, false), ':'), 1)."\n");
fflush(STDOUT);

$client = stream_socket_accept($server, 20);
fwrite($client, "* OK scripted ready\r\n");

$body = "Subject: bounce\r\n\r\nhello";

while (($line = fgets($client)) !== false) {
    $line = rtrim($line, "\r\n");
    file_put_contents($logFile, $line."\n", FILE_APPEND);
    [$tag, $command] = explode(' ', $line, 2) + [1 => ''];
    $reply = static fn (string $text) => fwrite($client, $text);

    switch (true) {
        case $command === 'CAPABILITY':
            $reply("* CAPABILITY IMAP4rev1 {$capabilities}\r\n{$tag} OK done\r\n");
            break;
        case str_starts_with($command, 'LOGIN'):
            $reply("{$tag} OK logged in\r\n");
            break;
        case str_starts_with($command, 'EXAMINE "Missing"') || str_starts_with($command, 'SELECT "Missing"'):
            $reply("{$tag} NO no such mailbox\r\n");
            break;
        case str_starts_with($command, 'EXAMINE') || str_starts_with($command, 'SELECT'):
            $mode = str_starts_with($command, 'EXAMINE') ? 'READ-ONLY' : 'READ-WRITE';
            $reply("* 2 EXISTS\r\n* 0 RECENT\r\n* OK [UIDVALIDITY 1] ok\r\n{$tag} OK [{$mode}] done\r\n");
            break;
        case str_starts_with($command, 'UID SEARCH'):
            $reply("* SEARCH 9 5 0\r\n{$tag} OK done\r\n");
            break;
        case str_starts_with($command, 'UID FETCH') && str_contains($command, 'BODY.PEEK'):
            $reply('* 1 FETCH (UID 5 RFC822.SIZE '.strlen($body).' BODY[] {'.strlen($body)."}\r\n{$body})\r\n{$tag} OK done\r\n");
            break;
        case str_starts_with($command, 'UID FETCH') && str_contains($capabilities, 'X-PADDED-DAY'):
            // RFC 3501 date-day-fixed: a single-digit day is padded with a space.
            $reply("* 1 FETCH (UID 5 RFC822.SIZE 42 INTERNALDATE \" 5-Oct-2026 10:00:00 +0000\")\r\n* 2 FETCH (UID 9 RFC822.SIZE 7 INTERNALDATE \"21-Oct-2026 11:30:00 +0200\")\r\n{$tag} OK done\r\n");
            break;
        case str_starts_with($command, 'UID FETCH'):
            $reply("* 1 FETCH (UID 5 RFC822.SIZE 42 INTERNALDATE \"20-Oct-2026 10:00:00 +0000\")\r\n* 2 FETCH (UID 9 RFC822.SIZE 7 INTERNALDATE \"21-Oct-2026 11:30:00 +0200\")\r\n{$tag} OK done\r\n");
            break;
        case str_starts_with($command, 'LIST'):
            $reply(str_contains($command, 'Processed') ? "* LIST (\\HasNoChildren) \"/\" \"Processed\"\r\n{$tag} OK done\r\n" : "{$tag} OK done\r\n");
            break;
        case $command === 'LOGOUT':
            $reply("* BYE\r\n{$tag} OK bye\r\n");
            break 2;
        default:
            $reply("{$tag} OK done\r\n");
    }
}
