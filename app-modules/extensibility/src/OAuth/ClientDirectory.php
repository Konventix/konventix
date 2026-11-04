<?php

declare(strict_types=1);

namespace Konventix\Extensibility\OAuth;

use Illuminate\Support\Str;
use Konventix\Extensibility\Models\McpClient;

/**
 * Looks an OAuth client up by the id a request presented. A value that is not
 * a UUID is not looked up at all.
 */
final class ClientDirectory
{
    public function find(mixed $clientId): ?McpClient
    {
        return is_string($clientId) && Str::isUuid($clientId) ? McpClient::query()->find($clientId) : null;
    }
}
