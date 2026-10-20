<?php

declare(strict_types=1);

namespace Konventix\Messaging\Enums;

/**
 * A delivery-log row's lifecycle (ADR-0041). `Held` is the digest/quiet-
 * hours state — visible in the log, never silently swallowed; the sweep
 * moves it on. `Sent` means the transport accepted the message; a collected
 * bounce refines it to `Bounced` (#562 D30), nothing ever rewrites it to
 * anything else.
 */
enum MessageStatus: string
{
    case Queued = 'queued';
    case Held = 'held';
    case Sent = 'sent';
    case Failed = 'failed';

    /**
     * Refused before dispatch — suppression list or preferences. The one
     * failure mode a messaging pipeline must not have is silence; this row
     * plus `MessageSuppressed` is how a caller learns the platform
     * declined to send.
     */
    case Suppressed = 'suppressed';

    /**
     * Never attempted, because the address can never receive it (#354) —
     * today a reserved-TLD placeholder such as `…@pending.invalid` (#293).
     * Differs from `Suppressed`, which is a choice (preferences) or a
     * deliverability fact the suppression list records: nothing about a
     * skipped row can change by waiting or by lifting an entry, so a resend
     * is refused. `MessageSuppressed` still fires, with the reason in
     * `status_reason`.
     */
    case Skipped = 'skipped';

    /**
     * Handed to the mailer, which delivered nothing: off production the
     * `MAIL_ALLOWLIST` guard dropped the recipient (ADR-0053, #226). No
     * `sent_at`, no quota use — the log must not claim a delivery that did
     * not happen. `status_reason` is `mail_allowlist`.
     */
    case Withheld = 'withheld';

    /**
     * Sent, then bounced (#562 D30): a refinement of `Sent`, set only on a
     * `sent` row by `RecordBounce`, keeping `sent_at`. `status_reason` is
     * `hard_bounce` or `soft_bounce` and never goes from hard back to soft.
     * Everything that counts mail sent counts these rows too
     * (`MailsSentQuery`, `SummariseMailWave`); quota and `messages_total`
     * already counted them at transport acceptance.
     */
    case Bounced = 'bounced';
}
