<?php

declare(strict_types=1);

namespace Konventix\Messaging\Contracts;

use Konventix\Messaging\Bounces\BounceInboxUnavailable;
use Konventix\Messaging\Bounces\BounceMailbox;

/**
 * Opens a bounce mailbox (#562 §5.2). The real one is
 * `Bounces\Imap\WebklexBounceInboxFactory`; tests bind an in-memory fake.
 */
interface BounceInboxFactory
{
    /**
     * Read-only opens the folder with EXAMINE: no flag, no move, no create.
     *
     * @throws BounceInboxUnavailable reason `connect`, `auth` or `folder`
     */
    public function open(BounceMailbox $mailbox, bool $readOnly = false): BounceInbox;
}
