<?php

declare(strict_types=1);

namespace Konventix\Commerce\WaitingRoom;

/**
 * What `IssueWaitingRoomTicket` hands back — freshly minted, or re-read
 * from an existing cookie/user mapping the store still recognizes.
 */
final readonly class WaitingRoomTicket
{
    public function __construct(
        public string $id,
        /** Null once the ticket has been admitted (popped from the queue). */
        public ?int $position,
        public bool $isAdmitted,
        /**
         * The browser id the gate must set as the `wr_client` cookie
         * ({@see ClientCookie}): set only for a new ticket (case 3) whose
         * request carried no valid one and passed the network ceiling.
         * Null means the browser already holds its cookie, or the ticket
         * was reused and nothing was charged.
         */
        public ?string $issuedClientId = null,
    ) {}
}
