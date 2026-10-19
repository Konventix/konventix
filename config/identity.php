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

];
