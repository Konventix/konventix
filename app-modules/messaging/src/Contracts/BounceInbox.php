<?php

declare(strict_types=1);

namespace Konventix\Messaging\Contracts;

use Konventix\Messaging\Bounces\BounceInboxUnavailable;
use Konventix\Messaging\Bounces\InboxMessage;

/**
 * One opened bounce folder (#562 §5.2). Konventix never deletes from it: a
 * handled mail is moved to `Processed` or `Unrecognised` (A3, A12). Every
 * method throws `BounceInboxUnavailable` on failure.
 */
interface BounceInbox
{
    /**
     * Creates the top-level folders that are missing — the only folder writes.
     *
     * @param  list<string>  $folders
     */
    public function ensureFolders(array $folders): void;

    /**
     * Every mail in the folder (D12: seen or not), oldest first, with its
     * size and internal date; no body.
     *
     * @return list<InboxMessage>
     */
    public function messages(int $limit): array;

    /** The raw RFC 5322 source, fetched without setting \Seen (BODY.PEEK). */
    public function raw(InboxMessage $message): string;

    public function move(InboxMessage $message, string $folder): void;

    /** How many mails the opened folder holds. */
    public function count(): int;

    public function close(): void;
}
