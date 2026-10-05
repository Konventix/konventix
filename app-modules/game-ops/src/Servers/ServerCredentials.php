<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers;

use LogicException;
use SensitiveParameter;

/**
 * A ready server's secrets (spec §5.1, §8.3). Deliberately not readonly-public:
 * the values are reachable through the two getters only, a dump shows
 * `[redacted]`, and serializing throws, so the credentials can never ride in
 * a queued job's payload, a cache entry or a session by accident.
 * `#[SensitiveParameter]` keeps them out of stack traces.
 *
 * `print_r`, `var_dump`, `json_encode` and `serialize` are safe. `var_export`,
 * an `(array)` cast and Symfony's VarDumper read the private properties
 * directly and bypass `__debugInfo()`: never use them on this object.
 */
final class ServerCredentials
{
    public function __construct(
        #[SensitiveParameter] private readonly string $rconPassword,
        #[SensitiveParameter] private readonly string $serverPassword,
    ) {}

    public function rconPassword(): string
    {
        return $this->rconPassword;
    }

    /**
     * Spawnpoint answers an empty string for a server without a join password.
     */
    public function serverPassword(): ?string
    {
        return $this->serverPassword === '' ? null : $this->serverPassword;
    }

    /**
     * @return array{rconPassword: string, serverPassword: string}
     */
    public function __debugInfo(): array
    {
        return ['rconPassword' => '[redacted]', 'serverPassword' => '[redacted]'];
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException('Server credentials are never serialized.');
    }
}
