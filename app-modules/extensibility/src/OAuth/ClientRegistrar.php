<?php

declare(strict_types=1);

namespace Konventix\Extensibility\OAuth;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Extensibility\Models\McpClient;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Observability\Metrics;

/**
 * Dynamic client registration (RFC 7591, D-MCP-02) for one operator's MCP
 * host. Open to anyone who can reach the host, by design of the MCP
 * authorization flow — so it grants nothing: the client created here is a
 * public client with the authorization-code and refresh-token grants and no
 * privileges until a person consents to it.
 *
 * Keeping the endpoint from being used to fill the table (review item 4):
 * a rate per address AND one per operator (`mcp-register`,
 * `mcp-register-operator`), a day's lifetime for a client that never got a
 * token (`mcp:prune`, hourly), and a ceiling on such clients that makes ROOM
 * instead of refusing: when it is reached the oldest unused registrations are
 * dropped. The table stays bounded, registration keeps working for everyone,
 * and the clients that go are those older than the operator rate allows an
 * attacker to have filled the ceiling with in a few minutes, never one whose
 * person is still on the consent screen. Each eviction is counted
 * (`extensibility_mcp_oauth_total{event="registration_cap_evicted"}`), so a
 * ceiling under pressure is visible.
 */
final class ClientRegistrar
{
    public const int MAX_REDIRECT_URIS = 5;

    /** Registrations that never got a token, per operator, before the oldest make room. */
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

        $this->makeRoom($operator);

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
     * Drops the oldest registrations without a token until there is room for one more.
     */
    private function makeRoom(Operator $operator): void
    {
        $unused = fn () => McpClient::query()
            ->where('operator_id', $operator->getKey())
            ->whereNotIn('id', fn ($q) => $q->select('client_id')->from('oauth_access_tokens'));

        $excess = $unused()->count() - (self::MAX_UNUSED - 1);

        if ($excess <= 0) {
            return;
        }

        $ids = $unused()->orderBy('created_at')->limit($excess)->pluck('id');

        DB::transaction(function () use ($ids): void {
            DB::table('oauth_auth_codes')->whereIn('client_id', $ids)->delete();
            DB::table('oauth_clients')->whereIn('id', $ids)->delete();
        });

        app(Metrics::class)->increment('extensibility_mcp_oauth_total', ['event' => 'registration_cap_evicted'], $ids->count());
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

        // Every member must be a string first: array_diff() casts, and a nested array is not castable (a 500, not a 400).
        if (! is_array($metadata[$key]) || array_filter($metadata[$key], static fn (mixed $v): bool => ! is_string($v)) !== [] || array_diff($metadata[$key], $allowed) !== []) {
            throw new InvalidClientMetadata('invalid_client_metadata', "{$key} may only contain: ".implode(', ', $allowed).'.');
        }
    }
}
