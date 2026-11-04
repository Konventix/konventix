<?php

declare(strict_types=1);

namespace Konventix\Extensibility\OAuth;

use Illuminate\Support\Str;
use Konventix\Extensibility\Models\McpClient;
use Konventix\Platform\Models\Operator;

/**
 * Dynamic client registration (RFC 7591, D-MCP-02) for one operator's MCP
 * host. Open to anyone who can reach the host, by design of the MCP
 * authorization flow — so it grants nothing: the client created here is a
 * public client with the authorization-code and refresh-token grants and no
 * privileges until a person consents to it. Rate limits and a ceiling on
 * not-yet-used clients keep the endpoint from being used to fill the table.
 */
final class ClientRegistrar
{
    public const int MAX_REDIRECT_URIS = 5;

    /** Registrations nobody has consented to yet, per operator, before registration answers 503. */
    public const int MAX_UNUSED = 500;

    /**
     * @param  array<string, mixed>  $metadata  the request body
     *
     * @throws InvalidClientMetadata
     */
    public function register(Operator $operator, array $metadata): McpClient
    {
        $uris = $metadata['redirect_uris'] ?? null;

        if (! is_array($uris) || $uris === [] || count($uris) > self::MAX_REDIRECT_URIS || ! array_is_list($uris)) {
            throw new InvalidClientMetadata('invalid_redirect_uri', 'redirect_uris must list one to '.self::MAX_REDIRECT_URIS.' URIs.');
        }

        foreach ($uris as $uri) {
            if (! is_string($uri) || ! RedirectUriPolicy::accepts($uri)) {
                throw new InvalidClientMetadata('invalid_redirect_uri', 'Redirect URIs must be https, or http on a loopback address, without a fragment.');
            }
        }

        $this->only($metadata, 'grant_types', ['authorization_code', 'refresh_token']);
        $this->only($metadata, 'response_types', ['code']);

        $method = $metadata['token_endpoint_auth_method'] ?? 'none';

        if ($method !== 'none') {
            throw new InvalidClientMetadata('invalid_client_metadata', 'Only public clients (token_endpoint_auth_method "none") are supported.');
        }

        if (isset($metadata['scope']) && (! is_string($metadata['scope']) || array_diff(preg_split('/\s+/', trim($metadata['scope'])) ?: [], ['mcp:use']) !== [])) {
            throw new InvalidClientMetadata('invalid_client_metadata', 'The only scope is mcp:use.');
        }

        if (McpClient::query()->where('operator_id', $operator->getKey())->where('created_at', '>', now()->subDay())->whereNotIn('id', fn ($q) => $q->select('client_id')->from('oauth_access_tokens'))->count() >= self::MAX_UNUSED) {
            throw new InvalidClientMetadata('temporarily_unavailable', 'Too many clients are waiting for approval. Try again later.', 503);
        }

        $client = new McpClient;
        $client->forceFill([
            'operator_id' => (string) $operator->getKey(),
            'name' => $this->name($metadata['client_name'] ?? null, (string) $uris[0]),
            'secret' => null,
            'redirect_uris' => array_values(array_unique($uris)),
            'grant_types' => ['authorization_code', 'refresh_token'],
            'revoked' => false,
        ])->save();

        return $client;
    }

    /**
     * What a person reads on the consent screen is chosen by the registering
     * party, so it is reduced to plain, short, single-line text: control and
     * bidirectional-override characters out, whitespace collapsed. It is
     * still untrusted — the consent screen shows the redirect host beside it
     * and renders it as text, never as markup.
     */
    private function name(mixed $name, string $firstUri): string
    {
        $clean = is_string($name) ? preg_replace(['/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', '/\s+/u'], ['', ' '], $name) : '';
        $clean = trim((string) $clean);

        return $clean === '' ? Str::limit(RedirectUriPolicy::host($firstUri), 100, '') : Str::limit($clean, 100, '');
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @param  list<string>  $allowed
     */
    private function only(array $metadata, string $key, array $allowed): void
    {
        if (! isset($metadata[$key])) {
            return;
        }

        if (! is_array($metadata[$key]) || array_diff($metadata[$key], $allowed) !== []) {
            throw new InvalidClientMetadata('invalid_client_metadata', "{$key} may only contain: ".implode(', ', $allowed).'.');
        }
    }
}
