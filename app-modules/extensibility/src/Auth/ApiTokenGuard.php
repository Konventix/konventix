<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Auth;

use Illuminate\Auth\GuardHelpers;
use Illuminate\Contracts\Auth\Guard;

/**
 * The `api` guard (ADR-0073): holds the token AuthenticateApiToken resolved
 * for this request and nothing else — no session, no cookie, no fallback.
 * The AuthManager is rebuilt per request under Octane, so nothing leaks.
 */
final class ApiTokenGuard implements Guard
{
    use GuardHelpers;

    public function user()
    {
        return $this->user;
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    public function validate(array $credentials = []): bool
    {
        return false;
    }
}
