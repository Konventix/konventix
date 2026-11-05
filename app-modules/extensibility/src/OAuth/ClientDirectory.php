<?php

declare(strict_types=1);

namespace Konventix\Extensibility\OAuth;

use Illuminate\Support\Facades\DB;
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

    /**
     * The redirect hosts (punycode) of every client this person holds or held a
     * grant for at one operator: what "a host you have approved before" means.
     *
     * @return list<string>
     */
    public function redirectHostsApprovedBy(string $userId, string $operatorId): array
    {
        $clients = McpClient::query()
            ->where('operator_id', $operatorId)
            ->whereIn('id', DB::table('oauth_access_tokens')->where('user_id', $userId)->select('client_id'))
            ->get();

        $hosts = [];

        foreach ($clients as $client) {
            foreach ($client->redirect_uris as $uri) {
                $hosts[] = RedirectUriPolicy::host($uri);
            }
        }

        return array_values(array_unique($hosts));
    }
}
