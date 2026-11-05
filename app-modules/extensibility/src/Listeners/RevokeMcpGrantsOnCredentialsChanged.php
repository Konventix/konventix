<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Listeners;

use Konventix\Extensibility\OAuth\GrantRevoker;
use Konventix\Identity\Events\UserCredentialsChanged;

/**
 * A password change, a password reset or "log out other sessions" ends every
 * MCP grant of that person (ADR-0096, review item L4). Someone who has just
 * learned their account may be in other hands expects that an AI client
 * connected earlier stops too, and a refresh token would otherwise outlive the
 * password that was changed to shut the intruder out. Cross-module through
 * Identity's contract event only (ADR-0004); ungated, like the merge listener.
 */
final class RevokeMcpGrantsOnCredentialsChanged
{
    public function __construct(private readonly GrantRevoker $revoker) {}

    public function handle(UserCredentialsChanged $event): void
    {
        $this->revoker->revokeForUser($event->userId);
    }
}
