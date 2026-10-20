<?php

declare(strict_types=1);

use Konventix\Messaging\Bounces\BounceInboxUnavailable;
use Konventix\Messaging\Bounces\BounceMailbox;
use Konventix\Messaging\Bounces\BounceMailboxProbe;
use Konventix\Messaging\Bounces\Imap\WebklexBounceInboxFactory;
use Konventix\Messaging\Bounces\InboxMessage;
use Konventix\Messaging\Contracts\BounceInbox;
use Konventix\Messaging\Contracts\BounceInboxFactory;

/**
 * #562 A6 / §10.4: "Verbindung testen" opens read-only, counts, closes, and
 * answers every failure with one sentence. `bounceProbe*` helpers are scoped
 * to this file.
 */
function bounceProbeMailbox(array $overrides = []): BounceMailbox
{
    return BounceMailbox::fromConfig(messagingBrandBounce($overrides), BounceMailbox::OPERATOR, 'operator')
        ?? throw new LogicException('incomplete test mailbox');
}

it('reports the folder and its message count and writes nothing', function (): void {
    $fake = messagingFakeInbox();
    $mailbox = bounceProbeMailbox();
    $fake->inbox($mailbox)->deliver('one');
    $fake->inbox($mailbox)->deliver('two');

    $result = app(BounceMailboxProbe::class)->test($mailbox);

    expect($result->ok)->toBeTrue()
        ->and($result->message)->toBe('Connected: folder "INBOX" holds 2 messages.')
        ->and($fake->opens)->toBe([['key' => $mailbox->key, 'readOnly' => true]])
        ->and($fake->inbox($mailbox)->created)->toBe([])
        ->and($fake->inbox($mailbox)->moves)->toBe([])
        ->and($fake->inbox($mailbox)->closed)->toBeTrue();
});

it('answers every failure with the same sentence', function (string $reason): void {
    $fake = messagingFakeInbox();
    $mailbox = bounceProbeMailbox();
    $fake->failOpen($mailbox, $reason);

    $result = app(BounceMailboxProbe::class)->test($mailbox);

    expect($result->ok)->toBeFalse()
        ->and($result->message)->toBe('The connection test failed. Check server, port, encryption, credentials and folder.');
})->with(BounceInboxUnavailable::REASONS);

it('answers an unexpected exception with the same sentence', function (): void {
    app()->instance(BounceInboxFactory::class, new class implements BounceInboxFactory
    {
        public function open(BounceMailbox $mailbox, bool $readOnly = false): BounceInbox
        {
            throw new RuntimeException('imap.secret-host.example said no to bounces');
        }
    });

    $result = app(BounceMailboxProbe::class)->test(bounceProbeMailbox());

    expect($result->ok)->toBeFalse()
        ->and($result->message)->not->toContain('secret-host');
});

it('maps a refused connection to the connect reason without leaking the host', function (): void {
    $mailbox = bounceProbeMailbox(['imap_host' => '127.0.0.1', 'imap_port' => 1]);

    try {
        app(WebklexBounceInboxFactory::class)->open($mailbox);
        $this->fail('The connection should have been refused.');
    } catch (BounceInboxUnavailable $unavailable) {
        expect($unavailable->reason)->toBe('connect')
            ->and($unavailable->getMessage())->not->toContain('127.0.0.1');
    }
});

it('is as strict as a real server in the fake inbox', function (): void {
    $fake = messagingFakeInbox();
    $mailbox = bounceProbeMailbox();
    $inbox = $fake->inbox($mailbox);
    $uid = $inbox->deliver('one');
    $fake->open($mailbox);

    $attempt = static function (Closure $call): ?string {
        try {
            $call();
        } catch (BounceInboxUnavailable $unavailable) {
            return $unavailable->reason;
        }

        return null;
    };

    expect($attempt(fn () => $inbox->move(new InboxMessage($uid, 3), 'Nowhere')))->toBe('move')
        ->and($attempt(fn () => $inbox->move(new InboxMessage(99, 3), 'Processed')))->toBe('move')
        ->and($attempt(fn () => $inbox->raw(new InboxMessage(99, 3))))->toBe('other')
        ->and($attempt(fn () => $fake->open(bounceProbeMailbox(['imap_folder' => 'Gone']))))->toBe('folder');

    $inbox->ensureFolders(['Processed']);
    $fake->open($mailbox, readOnly: true);

    expect($attempt(fn () => $inbox->move(new InboxMessage($uid, 3), 'Processed')))->toBe('move');
});
