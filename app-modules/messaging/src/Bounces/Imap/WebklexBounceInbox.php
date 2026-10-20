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
 * one uid (UIDPLUS); else refuse (`move`): a folder-wide
 * `EXPUNGE` could remove mails Konventix did not flag.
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
            // UNDELETED: a mail flagged \Deleted whose UID EXPUNGE failed, or
            // one a person deleted in a client, is not read again.
            $uids = array_values(array_filter(array_map('intval', (array) $this->connection->search(['UNDELETED'], IMAP::ST_UID)->validatedData()), static fn (int $uid): bool => $uid > 0));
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

            $messages[] = new InboxMessage($uid, (int) ($item['RFC822.SIZE'] ?? 0), self::date(self::internalDate($item)));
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
        $canMove = in_array('MOVE', $this->capabilities, true);

        // Neither MOVE nor UIDPLUS: the only way out is a folder-wide EXPUNGE,
        // which would take other people's \Deleted mails with it. Refuse
        // before anything is copied or flagged (#562 R2).
        if (! $canMove && ! in_array('UIDPLUS', $this->capabilities, true)) {
            throw new BounceInboxUnavailable('move');
        }

        try {
            if ($canMove) {
                $this->connection->moveMessage($folder, $message->uid, null, IMAP::ST_UID)->validatedData();

                return;
            }

            $this->connection->copyMessage($folder, $message->uid, null, IMAP::ST_UID)->validatedData();
            $this->connection->store(['\\Deleted'], $message->uid, null, '+', true, IMAP::ST_UID)->validatedData();
            $this->connection->requestAndResponse('UID EXPUNGE', [(string) $message->uid], true)->validatedData();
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

    /**
     * webklex splits the quoted INTERNALDATE ("20-Oct-2026 10:00:00 +0000") at
     * its spaces and pairs the pieces as further key/value entries; put it
     * back together. A single-digit day is space-padded (RFC 3501
     * date-day-fixed, `" 5-Oct-2026 …"`), so the first piece can be a lone
     * quote.
     *
     * @param  array<string, mixed>  $item
     */
    private static function internalDate(array $item): ?string
    {
        $value = $item['INTERNALDATE'] ?? null;

        if (! is_string($value)) {
            return null;
        }

        if (str_starts_with($value, '"') && ($value === '"' || ! str_ends_with($value, '"'))) {
            $parts = [$value];
            $after = false;

            foreach ($item as $key => $piece) {
                if ($key === 'INTERNALDATE') {
                    $after = true;

                    continue;
                }

                if (! $after) {
                    continue;
                }

                $parts[] = (string) $key;

                if (str_ends_with($parts[array_key_last($parts)], '"')) {
                    break;
                }

                $parts[] = is_string($piece) ? $piece : '';

                if (str_ends_with($parts[array_key_last($parts)], '"')) {
                    break;
                }
            }

            $value = implode(' ', $parts);
        }

        return trim($value, "\" \t");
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
