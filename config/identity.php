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
    ],

];
