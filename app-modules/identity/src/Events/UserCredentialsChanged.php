<?php

declare(strict_types=1);

namespace Konventix\Identity\Events;

/**
 * Contract event (SPEC.md): something that proves "this is still the account
 * holder" changed, so what was granted on the strength of the old proof is
 * suspect: the password was changed or reset, or the holder ended their other
 * sessions ("someone else may be in my account"). Extensibility ends the
 * person's MCP grants on it (ADR-0096); other modules may do the same with
 * their long-lived grants. Scalars only (ADR-0004).
 *
 * `reason` is one of `password-changed`, `password-reset`, `other-sessions-revoked`.
 */
final class UserCredentialsChanged
{
    public const string PASSWORD_CHANGED = 'password-changed';

    public const string PASSWORD_RESET = 'password-reset';

    public const string OTHER_SESSIONS_REVOKED = 'other-sessions-revoked';

    public function __construct(
        public readonly string $userId,
        public readonly string $reason,
        public readonly string $changedAt,
    ) {}
}
