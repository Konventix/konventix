<?php

declare(strict_types=1);

namespace Konventix\Messaging\Channels;

use RuntimeException;

/**
 * A channel handed a message to the transport and learned that nothing was
 * delivered, on purpose: off production the mail guard drops every recipient
 * outside `MAIL_ALLOWLIST` (ADR-0053, `GuardNonProductionMail`), and the
 * mailer then answers with no sent message. Not a failure — `SendQueuedMessage`
 * catches it, records the log row as `withheld` and does not retry — so the
 * delivery log never claims a delivery that did not happen (#226).
 *
 * `MailChannel` raises it whenever the real Mailer answers null, meaning a
 * `MessageSending` listener returned false. Today only
 * `GuardNonProductionMail` does (ADR-0053); a future halting listener must
 * revisit this mapping.
 */
final class DeliveryWithheld extends RuntimeException
{
    /** The `status_reason` the log row carries. */
    public const string REASON = 'mail_allowlist';
}
