<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Gdpr;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\GdprHandler;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Extensibility\OAuth\RedirectUriPolicy;

/**
 * An API token outlives the person who issued it (ADR-0073): erasure keeps the
 * token and forgets who issued or revoked it. The export lists what the user
 * issued — never a secret or a hash — and the MCP applications they connected (ADR-0096). Both methods are idempotent.
 */
final class ExtensibilityGdprHandler implements GdprHandler
{
    public function module(): string
    {
        return 'extensibility';
    }

    public function exportFor(SubjectRef $subject): array
    {
        if (! $subject->isAccountBacked()) {
            return [];
        }

        return [
            'api_tokens' => ApiToken::query()
                ->where('issued_by_user_id', $subject->userId)
                ->orderBy('id')
                ->get()
                ->map(fn (ApiToken $token): array => [
                    'name' => $token->name,
                    'created_at' => $token->created_at?->toIso8601String(),
                    'expires_at' => $token->expires_at?->toIso8601String(),
                    'revoked_at' => $token->revoked_at?->toIso8601String(),
                ])
                ->all(),
            // ADR-0096: the applications this person connected to the MCP server, and when. Never a token or its id.
            'mcp_grants' => DB::table('oauth_access_tokens as t')
                ->join('oauth_clients as c', 'c.id', '=', 't.client_id')
                ->where('t.user_id', $subject->userId)
                ->groupBy('c.id', 'c.name', 'c.redirect_uris')
                ->orderBy('c.name')
                ->selectRaw('c.name, c.redirect_uris, min(t.created_at) as first_connected_at, max(t.last_used_at) as last_used_at, bool_and(t.revoked) as revoked')
                ->get()
                ->map(fn (object $row): array => [
                    'application' => $row->name,
                    'redirect_host' => RedirectUriPolicy::host((string) (json_decode((string) $row->redirect_uris, true)[0] ?? '')),
                    'first_connected_at' => $row->first_connected_at === null ? null : Carbon::parse($row->first_connected_at)->toIso8601String(),
                    'last_used_at' => $row->last_used_at === null ? null : Carbon::parse($row->last_used_at)->toIso8601String(),
                    'revoked' => (bool) $row->revoked,
                ])
                ->all(),
        ];
    }

    public function delete(SubjectRef $subject, DeletionMode $mode): void
    {
        if (! $subject->isAccountBacked()) {
            return;
        }

        ApiToken::query()->where('issued_by_user_id', $subject->userId)->update(['issued_by_user_id' => null]);
        ApiToken::query()->where('revoked_by_user_id', $subject->userId)->update(['revoked_by_user_id' => null]);

        // ADR-0096: the person's OAuth grants are theirs and end with the account — tokens, refresh
        // tokens and open codes are deleted (not just revoked); the client rows stay, they belong to the operator.
        $tokenIds = DB::table('oauth_access_tokens')->where('user_id', $subject->userId)->pluck('id');
        DB::table('oauth_refresh_tokens')->whereIn('access_token_id', $tokenIds)->delete();
        DB::table('oauth_access_tokens')->whereIn('id', $tokenIds)->delete();
        DB::table('oauth_auth_codes')->where('user_id', $subject->userId)->delete();
        DB::table('oauth_clients')->where('revoked_by_user_id', $subject->userId)->update(['revoked_by_user_id' => null]);
    }
}
