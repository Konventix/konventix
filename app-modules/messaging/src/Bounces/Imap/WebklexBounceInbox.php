<?php

declare(strict_types=1);

namespace Konventix\Messaging\Bounces\Imap;

use Carbon\CarbonImmutable;
use Konventix\Messaging\Bounces\BounceInboxUnavailable;
use Konventix\Messaging\Bounces\InboxMessage;
use Konventix\Messaging\Contracts\BounceInbox;
use Throwable;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\Connection\Protocols\ImapProtocol;
use Webklex\PHPIMAP\IMAP;

/**
 * One selected (or examined) folder over webklex's protocol layer (#562 R2).
 * Deliberately not webklex's Folder/Message API: `Client::createFolder()`
 * expunges the folder, and `moveMessage()`'s own COPY fallback is never
 * reached (a `BAD` throws) and would be a folder-wide EXPUNGE. So: CAPABILITY
 * decides — `UID MOVE`; else `UID COPY` + `\Deleted` + `UID EXPUNGE` of that
 * one uid (UIDPLUS); else `EXPUNGE` as the RFC 3501 last resort, acceptable
 * in a mailbox used for nothing but bounces.
 */
final class WebklexBounceInbox implements BounceInbox
{
    /**
     * @param  list<string>  $capabilities  upper-case CAPABILITY tokens
     */
    public function __construct(
        private readonly Client $client,
        private readonly ImapProtocol $connection,
        private readonly array $capabilities,
        private readonly int $exists,
    ) {}

    public function ensureFolders(array $folders): void
    {
        try {
            foreach ($folders as $folder) {
                $listed = $this->connection->folders('', $folder)->validatedData();

                if (! is_array($listed) || $listed === []) {
                    $this->connection->createFolder($folder)->validatedData();
                }
            }
        } catch (Throwable) {
            throw new BounceInboxUnavailable('folder');
        }
    }

    public function messages(int $limit): array
    {
        try {
            $uids = array_map('intval', (array) $this->connection->search(['ALL'], IMAP::ST_UID)->validatedData());
            sort($uids);
            $uids = array_slice($uids, 0, $limit);

            if ($uids === []) {
                return [];
            }

            /** @var array<int|string, array<string, mixed>> $items */
            $items = (array) $this->connection->fetch(['RFC822.SIZE', 'INTERNALDATE'], $uids, null, IMAP::ST_UID)->validatedData();
        } catch (Throwable) {
            throw new BounceInboxUnavailable('other');
        }

        $messages = [];

        foreach ($uids as $uid) {
            $item = $items[$uid] ?? null;

            if (! is_array($item)) {
                continue;
            }

            $messages[] = new InboxMessage($uid, (int) ($item['RFC822.SIZE'] ?? 0), self::date($item['INTERNALDATE'] ?? null));
        }

        return $messages;
    }

    public function raw(InboxMessage $message): string
    {
        try {
            /** @var array<int|string, array<string, mixed>> $items */
            $items = (array) $this->connection->fetch(['RFC822.SIZE', 'BODY.PEEK[]'], [$message->uid], null, IMAP::ST_UID)->validatedData();
            $raw = $items[$message->uid]['BODY[]'] ?? null;
        } catch (Throwable) {
            throw new BounceInboxUnavailable('other');
        }

        if (! is_string($raw)) {
            throw new BounceInboxUnavailable('other');
        }

        return $raw;
    }

    public function move(InboxMessage $message, string $folder): void
    {
        try {
            if (in_array('MOVE', $this->capabilities, true)) {
                $this->connection->moveMessage($folder, $message->uid, null, IMAP::ST_UID)->validatedData();

                return;
            }

            $this->connection->copyMessage($folder, $message->uid, null, IMAP::ST_UID)->validatedData();
            $this->connection->store(['\Deleted'], $message->uid, null, '+', true, IMAP::ST_UID)->validatedData();

            if (in_array('UIDPLUS', $this->capabilities, true)) {
                $this->connection->requestAndResponse('UID EXPUNGE', [(string) $message->uid], true)->validatedData();

                return;
            }

            $this->connection->expunge()->validatedData();
        } catch (Throwable) {
            throw new BounceInboxUnavailable('move');
        }
    }

    public function count(): int
    {
        return $this->exists;
    }

    public function close(): void
    {
        try {
            $this->client->disconnect();
        } catch (Throwable) {
            // The session is over either way.
        }
    }

    private static function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (Throwable) {
            return null;
        }
    }
}
