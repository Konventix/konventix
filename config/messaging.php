<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Mail Quota
    |--------------------------------------------------------------------------
    |
    | How much mail one SMTP account may send per hour and per day before
    | Messaging holds further mail and releases it when the next window
    | opens (`Mail\MailQuota`, bugfix round 2026-09-21 Task 14). The
    | defaults are netcup's webhosting limits — 100 recipients per hour and
    | 500 per day (forum.netcup.de, read 2026-09-21) — because that is the
    | mailer the deployment's default transport sits behind; a provider
    | that allows more raises them in the environment. A brand that brings
    | its own SMTP transport counts against its own budget and may override
    | either value on its mail-settings row; brands sending through the
    | application's default mailer share one budget between them, since
    | they share the one account the provider is counting.
    |
    | An urgent single send (a resend from the console, a test mail) is
    | never held; it still counts. A bulk send — a fan-out such as an
    | announcement's mail wave (#354) — is held even when it is urgent.
    |
    | `bulk_share` is the share of every window a bulk fan-out may use; the
    | rest stays for transactional mail (order confirmations, password
    | resets). Operator decision 2026-09-24: an announcement to all users
    | must never consume 100 % of the quota. Clamped to 0.1..1.0 when read
    | (`MailQuota::scopeFor()`).
    |
    */

    'mail_quota' => [
        'per_hour' => (int) env('MAIL_QUOTA_PER_HOUR', 100),
        'per_day' => (int) env('MAIL_QUOTA_PER_DAY', 500),
        'bulk_share' => (float) env('MAIL_QUOTA_BULK_SHARE', 0.7),
    ],

];
