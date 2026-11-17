<?php

declare(strict_types=1);

namespace Konventix\GameOps\Enums;

/**
 * The two systems a brand connects GameOps to (design §4.2).
 */
enum ConnectionKind: string
{
    case Spawnpoint = 'spawnpoint';
    case Tmt2 = 'tmt2';

    /**
     * The system's name as the desk and failure details say it.
     */
    public function label(): string
    {
        return match ($this) {
            self::Spawnpoint => 'Spawnpoint',
            self::Tmt2 => 'TMT2',
        };
    }

    /**
     * The keys stored in `secrets` for this kind, each with the
     * `ConnectionInput` property the console sends it in. The client id and
     * the URLs are configuration rather than secrets, but live in the same
     * encrypted column so a connection is one row.
     *
     * @return array<string, string>
     */
    public function secretKeys(): array
    {
        return match ($this) {
            self::Spawnpoint => [
                'token_url' => 'tokenUrl',
                'client_id' => 'clientId',
                'username' => 'username',
                'password' => 'password',
                'webhook_hmac' => 'webhookHmac',
            ],
            self::Tmt2 => [
                'token' => 'token',
                'webhook_base_url' => 'webhookBaseUrl',
            ],
        };
    }

    /**
     * The keys the console never sends back — it says whether they are set.
     *
     * @return list<string>
     */
    public function writeOnlyKeys(): array
    {
        return match ($this) {
            self::Spawnpoint => ['password', 'webhook_hmac'],
            self::Tmt2 => ['token'],
        };
    }
}
