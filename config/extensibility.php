<?php

declare(strict_types=1);

return [
    'api' => [
        // ADR-0073 point 7: limits are configuration, keyed per token.
        'per_minute' => (int) env('KONVENTIX_API_PER_MINUTE', 600),
        'import_per_minute' => (int) env('KONVENTIX_API_IMPORT_PER_MINUTE', 60),
        // #736: file uploads per token per minute (10 MB each; the general limit would allow 6 GB a minute).
        'upload_per_minute' => (int) env('KONVENTIX_API_UPLOAD_PER_MINUTE', 30),
        // #383: failed authentications one client address may make per minute
        // before it is refused without a lookup. Successful requests never count.
        'auth_failures_per_minute' => (int) env('KONVENTIX_API_AUTH_FAILURES_PER_MINUTE', 60),
    ],

    /*
    | The MCP server (ADR-0096). Every number here is configuration, not code,
    | like the token API's: an operator who needs a different limit changes
    | the environment, never the release.
    */
    'mcp' => [
        // Tool calls per person AND client per minute (D-MCP-01 reads and writes alike).
        'tool_calls_per_minute' => (int) env('KONVENTIX_MCP_CALLS_PER_MINUTE', 120),
        // The MCP endpoint's own ceiling per client, in front of the tool limit: protocol chatter (initialize, tools/list).
        'requests_per_minute' => (int) env('KONVENTIX_MCP_REQUESTS_PER_MINUTE', 300),
        // Dynamic client registration is unauthenticated by design (RFC 7591): per address and hour, and
        // per operator and hour on top, so many addresses together cannot fill the table either.
        'registrations_per_hour' => (int) env('KONVENTIX_MCP_REGISTRATIONS_PER_HOUR', 20),
        'registrations_per_hour_operator' => (int) env('KONVENTIX_MCP_REGISTRATIONS_PER_HOUR_OPERATOR', 100),
        // The token and revocation endpoints: every request per address ...
        'token_per_minute' => (int) env('KONVENTIX_MCP_TOKEN_PER_MINUTE', 30),
        // ... and FAILED token requests per client AND address. Successes never count and another
        // address never shares the bucket, so nobody can lock a client out by naming its id.
        'token_failures_per_minute' => (int) env('KONVENTIX_MCP_TOKEN_FAILURES_PER_MINUTE', 10),
        'authorize_per_minute' => (int) env('KONVENTIX_MCP_AUTHORIZE_PER_MINUTE', 30),
        // Short-lived access tokens, rotated refresh tokens (D-MCP-02).
        'access_token_minutes' => (int) env('KONVENTIX_MCP_ACCESS_TOKEN_MINUTES', 30),
        'refresh_token_days' => (int) env('KONVENTIX_MCP_REFRESH_TOKEN_DAYS', 14),
        // An authorization code lives this long (never more than ten minutes, the library's own ceiling).
        'auth_code_minutes' => (int) env('KONVENTIX_MCP_AUTH_CODE_MINUTES', 5),
        // A person's grant to a client ends this many days after they consented, however often it was
        // refreshed: they approve again (the refresh token's own lifetime slides, this one does not).
        'grant_lifetime_days' => (int) env('KONVENTIX_MCP_GRANT_LIFETIME_DAYS', 90),
        // A dynamically registered client nobody ever consented for is removed after this many hours.
        'unused_client_hours' => (int) env('KONVENTIX_MCP_UNUSED_CLIENT_HOURS', 24),
    ],
];
