<?php

declare(strict_types=1);

namespace Konventix\Messaging\Bounces;

use Konventix\Messaging\Contracts\BounceInboxFactory;
use Konventix\Messaging\Data\BounceMailboxTestData;
use Throwable;

/**
 * "Verbindung testen" (#562 A6): open read-only (EXAMINE), count, close.
 * Creates no folder, moves and flags nothing, logs nothing. Every failure,
 * an unexpected exception included, is the same answer (§10.4). The caller
 * gates and throttles; this only probes.
 */
final class BounceMailboxProbe
{
    public function __construct(private readonly BounceInboxFactory $factory) {}

    public function test(BounceMailbox $mailbox): BounceMailboxTestData
    {
        try {
            $inbox = $this->factory->open($mailbox, readOnly: true);

            try {
                return BounceMailboxTestData::succeeded($mailbox->folder, $inbox->count());
            } finally {
                $inbox->close();
            }
        } catch (Throwable) {
            return BounceMailboxTestData::failed();
        }
    }
}
