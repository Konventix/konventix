<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Template override engine (#745)
    |--------------------------------------------------------------------------
    |
    | `blade` renders a brand's template override through Blade behind
    | `TemplateOverrideGuard`, as always. `interpreter` runs overrides through
    | `TemplateInterpreter`, which never compiles anything to PHP. The default
    | stays `blade` until the operator has compared the stored overrides with
    | `php artisan messaging:compare-template-engines` and switches it on with
    | MESSAGING_TEMPLATE_ENGINE=interpreter. The code's default templates are
    | Blade in both modes.
    */
    'templates' => [
        'engine' => env('MESSAGING_TEMPLATE_ENGINE', 'blade'),
    ],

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

    /*
    |--------------------------------------------------------------------------
    | Bounce mailbox (#562, ADR-0084)
    |--------------------------------------------------------------------------
    |
    | The operator's default bounce mailbox: mail sent through the default
    | transport gets this address as its envelope sender (Return-Path), as
    | VERP `bounces+<token>@domain` unless `verp` is off, and
    | `messaging:collect-bounces` reads the mailbox over IMAP every five
    | minutes. The console (Mail settings › Operator) overrides each value.
    | The feature is OFF until address, IMAP host, username and password all
    | resolve: nothing here is set by default. Encryption is `ssl` (implicit
    | TLS) or `starttls`; certificates are always verified; `none` is
    | accepted only with APP_ENV=local.
    |
    | Not in the environment: the per-run cap, the size ceiling (larger
    | mail is never fetched), the IMAP timeout, the run's wall-clock budget
    | (a run stops taking mail after four minutes; the schedule's overlap
    | lock expires after fifteen), the soft-bounce rule (the third soft
    | bounce for one address within seven days suppresses it) and the
    | longest base local part VERP leaves room for (64 - 38).
    |
    */

    'bounces' => [
        'address' => env('MAIL_BOUNCE_ADDRESS'),
        // on/off, yes/no, true/false, 1/0; anything else keeps VERP on.
        'verp' => filter_var(env('MAIL_BOUNCE_VERP', true), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true,
        'imap' => [
            'host' => env('MAIL_BOUNCE_IMAP_HOST'),
            'port' => (int) env('MAIL_BOUNCE_IMAP_PORT', 993),
            'encryption' => env('MAIL_BOUNCE_IMAP_ENCRYPTION', 'ssl'),
            'username' => env('MAIL_BOUNCE_IMAP_USERNAME'),
            'password' => env('MAIL_BOUNCE_IMAP_PASSWORD'),
            'folder' => env('MAIL_BOUNCE_IMAP_FOLDER', 'INBOX'),
        ],
        'per_run' => 200,
        'max_bytes' => 2 * 1024 * 1024,
        'timeout' => 15,
        'run_budget_seconds' => 240,
        'soft_threshold' => 3,
        'soft_window_days' => 7,
        'max_local_part' => 26,
    ],

];
