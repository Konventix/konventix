<?php

declare(strict_types=1);

use Konventix\Messaging\Bounces\BounceInboxUnavailable;
use Konventix\Messaging\Bounces\BounceMailbox;
use Konventix\Messaging\Bounces\Imap\WebklexBounceInboxFactory;
use Konventix\Messaging\Bounces\InboxMessage;

/**
 * #562 R2: the real webklex adapter against a scripted plain-text IMAP server
 * on the loopback (a child PHP process; no external network). Plain text is
 * allowed only because this test pretends to be the `local` environment.
 */
function adapterServer(string $capabilities): array
{
    $log = tempnam(sys_get_temp_dir(), 'imaplog');
    $process = proc_open([PHP_BINARY, __DIR__.'/Support/scripted-imap-server.php', $capabilities, $log], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $port = (int) trim((string) fgets($pipes[1]));

    return [$process, $port, $log];
}

function adapterOpen(string $capabilities, bool $readOnly = false, string $folder = 'INBOX'): array
{
    app()->detectEnvironment(static fn (): string => 'local');
    config(['messaging.bounces.timeout' => 5]);

    [$process, $port, $log] = adapterServer($capabilities);
    $mailbox = BounceMailbox::fromConfig(messagingBrandBounce([
        'imap_host' => '127.0.0.1', 'imap_port' => $port, 'imap_encryption' => 'none', 'imap_folder' => $folder,
    ]), BounceMailbox::OPERATOR, 'operator') ?? throw new LogicException('incomplete test mailbox');

    try {
        $inbox = app(WebklexBounceInboxFactory::class)->open($mailbox, $readOnly);
    } catch (BounceInboxUnavailable $unavailable) {
        proc_terminate($process);
        proc_close($process);
        @unlink($log);
        throw $unavailable;
    }

    return [$inbox, $process, $log];
}

function adapterCommands(string $log): array
{
    return array_map(static fn (string $line): string => preg_replace('/^\S+ /', '', $line), file($log, FILE_IGNORE_NEW_LINES));
}

function adapterFinish(mixed $inbox, mixed $process, string $log): array
{
    $inbox->close();
    $commands = adapterCommands($log);
    proc_close($process);
    unlink($log);

    return $commands;
}

it('reads capabilities, examines read-only and counts the folder', function (): void {
    [$inbox, $process, $log] = adapterOpen('MOVE UIDPLUS', readOnly: true);

    expect($inbox->count())->toBe(2);

    $commands = adapterFinish($inbox, $process, $log);
    expect($commands)->toContain('CAPABILITY', 'EXAMINE "INBOX"')->not->toContain('SELECT "INBOX"');
});

it('selects read-write when not read-only', function (): void {
    [$inbox, $process, $log] = adapterOpen('MOVE');

    expect(adapterFinish($inbox, $process, $log))->toContain('SELECT "INBOX"');
});

it('maps a missing folder to the folder reason', function (): void {
    expect(fn () => adapterOpen('MOVE', folder: 'Missing'))->toThrow(BounceInboxUnavailable::class);

    try {
        adapterOpen('MOVE', folder: 'Missing');
    } catch (BounceInboxUnavailable $unavailable) {
        expect($unavailable->reason)->toBe('folder');
    }
});

it('lists the undeleted uids oldest first with size and internal date, skipping uid 0', function (): void {
    [$inbox, $process, $log] = adapterOpen('MOVE');

    $messages = $inbox->messages(10);

    expect(array_map(fn (InboxMessage $m) => [$m->uid, $m->size], $messages))->toBe([[5, 42], [9, 7]])
        ->and($messages[0]->internalDate?->toIso8601String())->toBe('2026-10-20T10:00:00+00:00')
        ->and($messages[1]->internalDate?->toIso8601String())->toBe('2026-10-21T09:30:00+00:00');

    $commands = adapterFinish($inbox, $process, $log);
    expect($commands)->toContain('UID SEARCH UNDELETED')->not->toContain('UID SEARCH ALL');
});

it('reads a space-padded single-digit INTERNALDATE day', function (): void {
    [$inbox, $process, $log] = adapterOpen('MOVE X-PADDED-DAY');

    $messages = $inbox->messages(10);

    expect($messages[0]->internalDate?->toIso8601String())->toBe('2026-10-05T10:00:00+00:00')
        ->and($messages[1]->internalDate?->toIso8601String())->toBe('2026-10-21T09:30:00+00:00');

    adapterFinish($inbox, $process, $log);
});

it('fetches the raw source with BODY.PEEK so nothing is marked seen', function (): void {
    [$inbox, $process, $log] = adapterOpen('MOVE');

    expect($inbox->raw(new InboxMessage(5, 23)))->toBe("Subject: bounce\r\n\r\nhello");

    $commands = adapterFinish($inbox, $process, $log);
    expect(implode("\n", $commands))->toContain('BODY.PEEK[]')->not->toContain('BODY[]');
});

it('moves with UID MOVE when the server offers MOVE', function (): void {
    [$inbox, $process, $log] = adapterOpen('MOVE UIDPLUS');

    $inbox->move(new InboxMessage(5, 23), 'Processed');

    $commands = adapterFinish($inbox, $process, $log);
    expect($commands)->toContain('UID MOVE 5 "Processed"')
        ->and(implode("\n", $commands))->not->toContain('EXPUNGE')->not->toContain('COPY');
});

it('copies, flags and expunges that one uid when only UIDPLUS is offered', function (): void {
    [$inbox, $process, $log] = adapterOpen('UIDPLUS');

    $inbox->move(new InboxMessage(5, 23), 'Processed');

    $commands = adapterFinish($inbox, $process, $log);
    expect($commands)->toContain('UID COPY 5 "Processed"', 'UID EXPUNGE 5')
        ->and(array_values(array_filter($commands, fn ($c) => str_contains($c, 'STORE'))))->toHaveCount(1)
        ->and($commands)->not->toContain('EXPUNGE');
});

it('refuses to move without MOVE or UIDPLUS and touches nothing', function (): void {
    [$inbox, $process, $log] = adapterOpen('IDLE');

    try {
        $inbox->move(new InboxMessage(5, 23), 'Processed');
        $this->fail('The move should have been refused.');
    } catch (BounceInboxUnavailable $unavailable) {
        expect($unavailable->reason)->toBe('move');
    }

    $commands = adapterFinish($inbox, $process, $log);
    expect(implode("\n", $commands))->not->toContain('COPY')->not->toContain('STORE')->not->toContain('EXPUNGE');
});

it('creates only the folders that are missing', function (): void {
    [$inbox, $process, $log] = adapterOpen('MOVE');

    $inbox->ensureFolders(['Processed', 'Unrecognised']);

    $commands = adapterFinish($inbox, $process, $log);
    $creates = array_values(array_filter($commands, fn ($c) => str_starts_with($c, 'CREATE')));
    expect($creates)->toBe(['CREATE "Unrecognised"']);
});
