<?php

declare(strict_types=1);

namespace Konventix\Messaging\Bounces\Imap;

use Konventix\Messaging\Bounces\BounceInboxUnavailable;
use Konventix\Messaging\Bounces\BounceMailbox;
use Konventix\Messaging\Contracts\BounceInbox;
use Konventix\Messaging\Contracts\BounceInboxFactory;
use Throwable;
use Webklex\PHPIMAP\ClientManager;
use Webklex\PHPIMAP\Connection\Protocols\ImapProtocol;
use Webklex\PHPIMAP\Exceptions\AuthFailedException;
use Webklex\PHPIMAP\Exceptions\ImapBadRequestException;
use Webklex\PHPIMAP\Exceptions\ImapServerErrorException;
use Webklex\PHPIMAP\Exceptions\ResponseException;

/**
 * The only place that opens IMAP (#562 §5.2, R2). A new `ClientManager` per
 * `open()` (nothing shared across Octane requests), certificates always
 * verified (D21), connect and read timeout `messaging.bounces.timeout`.
 * Failures become `BounceInboxUnavailable` with a reason and nothing else.
 */
final class WebklexBounceInboxFactory implements BounceInboxFactory
{
    public function open(BounceMailbox $mailbox, bool $readOnly = false): BounceInbox
    {
        try {
            $client = (new ClientManager)->make([
                'host' => $mailbox->host,
                'port' => $mailbox->port,
                'protocol' => 'imap',
                'encryption' => $mailbox->encryption === 'none' ? 'notls' : $mailbox->encryption,
                'validate_cert' => true,
                'username' => $mailbox->username,
                'password' => $mailbox->password(),
                'authentication' => null,
                'timeout' => (int) config('messaging.bounces.timeout', 15),
            ]);

            $client->connect();
        } catch (AuthFailedException|ImapServerErrorException|ImapBadRequestException|ResponseException) {
            throw new BounceInboxUnavailable('auth');
        } catch (Throwable) {
            throw new BounceInboxUnavailable('connect');
        }

        try {
            /** @var ImapProtocol $connection */
            $connection = $client->getConnection();
            $status = ($readOnly ? $connection->examineFolder($mailbox->folder) : $connection->selectFolder($mailbox->folder))->validatedData();
            $capabilities = array_values(array_map(static fn (mixed $token): string => strtoupper((string) $token), (array) $connection->getCapabilities()->validatedData()));
        } catch (Throwable) {
            self::quietly(fn () => $client->disconnect());

            throw new BounceInboxUnavailable('folder');
        }

        return new WebklexBounceInbox($client, $connection, $capabilities, (int) ($status['exists'] ?? 0));
    }

    private static function quietly(callable $call): void
    {
        try {
            $call();
        } catch (Throwable) {
            // Closing a broken session is best effort.
        }
    }
}
