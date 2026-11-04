<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Listeners;

use Illuminate\Support\Facades\DB;
use Konventix\Identity\Events\AccountsMerged;

/**
 * #285 for the MCP grants (ADR-0096): a grant is a person's consent that an
 * application act with THEIR rights. The closed account's rights are gone
 * (its roles moved to the survivor), and the survivor never consented to
 * those applications, so nothing moves: every access token, refresh token
 * and unredeemed authorization code of the closed account is revoked, and
 * the survivor connects the applications again if they want to. Revoking is
 * the only safe reading of "move" for a consent. Inside the merge
 * transaction, ungated.
 */
final class MoveExtensibilityDataOnAccountsMerged
{
    public function handle(AccountsMerged $event): void
    {
        $tokenIds = DB::table('oauth_access_tokens')->where('user_id', $event->mergedUserId)->pluck('id');

        DB::table('oauth_access_tokens')->whereIn('id', $tokenIds)->update(['revoked' => true]);
        DB::table('oauth_refresh_tokens')->whereIn('access_token_id', $tokenIds)->update(['revoked' => true]);
        DB::table('oauth_auth_codes')->where('user_id', $event->mergedUserId)->update(['revoked' => true]);
    }
}
