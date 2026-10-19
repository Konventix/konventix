<?php

declare(strict_types=1);

namespace Konventix\Identity\ConsoleSso;

use Konventix\Identity\Models\User;

/**
 * What `SignInWithConsoleOidc` decided (#534): an account to log in, or the
 * reason there is none.
 */
final readonly class ConsoleOidcSignInResult
{
    private function __construct(
        public ConsoleOidcOutcome $outcome,
        public ?User $user,
    ) {}

    public static function signedIn(User $user): self
    {
        return new self(ConsoleOidcOutcome::SignedIn, $user);
    }

    public static function refused(ConsoleOidcOutcome $outcome): self
    {
        return new self($outcome, null);
    }
}
