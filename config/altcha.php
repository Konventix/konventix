<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| ALTCHA proof of work (#770)
|--------------------------------------------------------------------------
|
| Self-hosted: the browser solves a small proof-of-work challenge this
| application issued and signed itself. No external service, no cookies, no
| fingerprinting (D-BOT-06 keeps Anubis out of this). The HMAC secrets are
| derived from APP_KEY (`AltchaChallenges`), so there is no new secret.
|
| Each switch is the instant rollback that needs no release.
*/
return [

    // Sign-up (`POST /register`): always asks for a solved challenge. The
    // widget starts by itself, a person sees a status line and nothing to do.
    'signup' => (bool) env('ALTCHA_SIGNUP_ENABLED', true),

    // Sign-in (`POST /login`): asks only once `login_failures` sign-ins failed
    // for the submitted address or for the requester's IP, until a success
    // clears the count.
    'login' => (bool) env('ALTCHA_LOGIN_ENABLED', true),

    'login_failures' => max(1, (int) env('ALTCHA_LOGIN_FAILURES', 3)),

    // How long a failure count lives without another failure.
    'login_window_minutes' => max(1, (int) env('ALTCHA_LOGIN_WINDOW_MINUTES', 60)),

    // Difficulty. The server picks a counter in [max_number / 2, max_number]
    // and the browser walks counters from zero, each one a PBKDF2 run of
    // `cost` iterations: the work is about 0.75 x max_number x cost.
    'max_number' => max(2, (int) env('ALTCHA_MAX_NUMBER', 10_000)),

    'cost' => max(1, (int) env('ALTCHA_COST', 2_000)),

    // How long a challenge may be solved and spent. A sign-up form takes a
    // while to fill in, so this is generous; a solution is single use.
    'ttl_minutes' => max(1, (int) env('ALTCHA_TTL_MINUTES', 30)),

    // `GET /captcha/challenge`: per IP, no session.
    'challenges_per_minute' => max(1, (int) env('ALTCHA_CHALLENGES_PER_MINUTE', 30)),
];
