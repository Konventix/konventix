<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Sessions
    |--------------------------------------------------------------------------
    |
    | D-IDP-17: the per-user session index `Sessions\IndexedRedisSessionHandler`
    | keeps beside the session payloads, so the Security page can list a
    | person's sessions on the redis driver and not only on the database one.
    |
    | Deliberately no env variable and no chart value: both defaults are
    | correct on every deployment, and a mismatch between two roles writing
    | the same index (web, Horizon, scheduler) would split a person's list in
    | half. The test suite overrides `index_prefix` in-process so a real-redis
    | test cannot touch the keys a running instance sharing that Redis reads.
    |
    | `connection` falls back to `session.connection`, which is where
    | `SessionManager::createRedisDriver()` puts the payloads themselves — an
    | unset `SESSION_CONNECTION` therefore means the *default* connection for
    | both halves, so a flush of that database drops index and payload
    | together rather than leaving a list of sessions that no longer exist.
    |
    | The index relies on `maxmemory-policy=noeviction` (the deployment's
    | Redis setting): an evicted meta hash is a working session that silently
    | disappears from its owner's list.
    |
    */

    'sessions' => [
        'index_prefix' => 'sessions:',
        'connection' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Sign-in providers
    |--------------------------------------------------------------------------
    |
    | #533 (ADR-0082): whether people may sign up, log in and link an account
    | with each provider, before the operator or a brand says otherwise in the
    | console (`Social\SocialProviderSettings` resolves brand → operator →
    | here). Steam keeps what it always did; Discord starts off. Discord is
    | offered nowhere, whatever these say, until its client id and secret
    | resolve (`services.discord`, or the console). The chart sets these from
    | `social.providers.<provider>.*`.
    |
    */

    'social' => [
        'providers' => [
            'steam' => [
                'signup' => filter_var(env('SOCIAL_STEAM_SIGNUP', true), FILTER_VALIDATE_BOOL),
                'login' => filter_var(env('SOCIAL_STEAM_LOGIN', true), FILTER_VALIDATE_BOOL),
                'link' => filter_var(env('SOCIAL_STEAM_LINK', true), FILTER_VALIDATE_BOOL),
            ],
            'discord' => [
                'signup' => filter_var(env('SOCIAL_DISCORD_SIGNUP', false), FILTER_VALIDATE_BOOL),
                'login' => filter_var(env('SOCIAL_DISCORD_LOGIN', false), FILTER_VALIDATE_BOOL),
                'link' => filter_var(env('SOCIAL_DISCORD_LINK', false), FILTER_VALIDATE_BOOL),
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Console sign-in through OIDC (#534)
    |--------------------------------------------------------------------------
    |
    | Defaults for the operator console's single sign-on. Every value except
    | the break-glass list may be overridden in the console (page
    | "Konsolen-Login"); `ConsoleSso\ConsoleOidcSettings` is the one place that
    | answers which value applies. The break-glass list is configuration only
    | on purpose: the page that could edit it is what it gets people back
    | into. `CONSOLE_OIDC_BREAK_GLASS_EMAILS` is comma-separated; the chart
    | fills it from `consoleOidc.breakGlassEmails`, else `install.adminEmail`.
    | The client secret arrives through the chart's `social` secret group.
    |
    */

    'console_oidc' => [
        'enabled' => (bool) env('CONSOLE_OIDC_ENABLED', false),
        'enforce' => (bool) env('CONSOLE_OIDC_ENFORCE', false),
        'issuer' => env('CONSOLE_OIDC_ISSUER'),
        'client_id' => env('CONSOLE_OIDC_CLIENT_ID'),
        'client_secret' => env('CONSOLE_OIDC_CLIENT_SECRET'),
        'scopes' => env('CONSOLE_OIDC_SCOPES', 'openid profile email groups'),
        'button_label' => env('CONSOLE_OIDC_BUTTON_LABEL', 'Single Sign-On'),
        'groups_claim' => env('CONSOLE_OIDC_GROUPS_CLAIM', 'groups'),
        'break_glass_emails' => env('CONSOLE_OIDC_BREAK_GLASS_EMAILS', ''),
        // #753: when the identity provider stops sending the group that maps
        // the operator's admin role, the role sync normally takes the role
        // from the account at its next sign-in, even from the last holder
        // (the "last admin" rule of RevokeRoleFromUser needs an actor and the
        // sync has none). On, the sync leaves the role with its last holder
        // and logs a warning; it is taken once somebody else holds it. Off by
        // default: the provider stays the authority, as before.
        'keep_last_admin' => (bool) env('CONSOLE_OIDC_KEEP_LAST_ADMIN', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Accounts that never confirmed their address (#771, D-BOT-05)
    |--------------------------------------------------------------------------
    |
    | Bots sign up with random names and never confirm. When this is on, a
    | daily run (`identity:purge-unconfirmed-accounts`) removes accounts whose
    | address was never confirmed `days` days after sign-up and that hold
    | nothing, through the normal subject deletion. OFF by default: nothing is
    | ever deleted until an operator sets IDENTITY_UNCONFIRMED_CLEANUP_ENABLED
    | to true, and while it is off the command only reports (a dry run).
    | `max_per_run` caps one run, so a wrong setting cannot empty the table in
    | a night. See docs/data-retention.md.
    |
    */

    'unconfirmed_cleanup' => [
        'enabled' => (bool) env('IDENTITY_UNCONFIRMED_CLEANUP_ENABLED', false),
        'days' => max(1, (int) env('IDENTITY_UNCONFIRMED_CLEANUP_DAYS', 7)),
        'max_per_run' => max(1, (int) env('IDENTITY_UNCONFIRMED_CLEANUP_MAX_PER_RUN', 200)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Bot protection (#767, #768, #769; D-BOT-01 to D-BOT-03)
    |--------------------------------------------------------------------------
    |
    | Three switches, each on by default, each its own env. Turning one off
    | removes exactly that protection and nothing else.
    |
    | `signup_form`: the hidden field and the signed time stamp on `POST
    | /register` and the social sign-up completion; a filled field, a missing
    | or replayed stamp, or a submission faster than `min_fill_seconds`
    | answers a neutral refusal and creates nothing.
    |
    | `tor.block`: registration (not sign-in) from a Tor exit node is refused
    | with a friendly message. The exit list is fetched hourly from the Tor
    | Project; a failed fetch keeps the last list, and a list that is empty or
    | older than `tor.max_age_hours` blocks nothing. `tor.min_entries` is the
    | smallest answer taken for a real list, so a truncated download cannot
    | replace a good one. Config only, no env.
    |
    | `login_account_limit`: failed sign-ins per submitted address across all
    | IPs, next to the per-minute limit per address and IP; beyond the ceiling a
    | wrong password is refused at once, the right one always signs in and
    | clears the counter (no lockout).
    |
    */

    'bot_guard' => [
        'signup_form' => [
            'enabled' => filter_var(env('BOT_GUARD_SIGNUP_FORM', true), FILTER_VALIDATE_BOOL),
            'min_fill_seconds' => (int) env('BOT_GUARD_SIGNUP_MIN_FILL_SECONDS', 3),
            // A form older than this is refused (reload the page); it also
            // bounds how long a stamp's single-use mark has to be kept.
            'max_age_seconds' => 86400,
        ],
        'tor' => [
            'block' => filter_var(env('BOT_GUARD_TOR_BLOCK', true), FILTER_VALIDATE_BOOL),
            'list_url' => env('BOT_GUARD_TOR_LIST_URL', 'https://check.torproject.org/torbulkexitlist'),
            'max_age_hours' => (int) env('BOT_GUARD_TOR_LIST_MAX_AGE_HOURS', 24),
            'min_entries' => 20,
        ],
        'login_account_limit' => [
            'enabled' => filter_var(env('BOT_GUARD_LOGIN_ACCOUNT_LIMIT', true), FILTER_VALIDATE_BOOL),
            'attempts' => (int) env('BOT_GUARD_LOGIN_ACCOUNT_LIMIT_ATTEMPTS', 20),
            'minutes' => (int) env('BOT_GUARD_LOGIN_ACCOUNT_LIMIT_MINUTES', 60),
        ],
    ],

];
