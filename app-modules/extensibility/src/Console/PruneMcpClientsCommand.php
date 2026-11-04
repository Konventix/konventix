<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Dynamic registration is open to anyone who can reach the MCP host
 * (ADR-0096), and an MCP client registers again on every fresh connection.
 * This removes the registrations nobody ever consented to — no token was
 * ever issued — once they are a few days old, and expired authorization codes
 * and tokens that were revoked or lapsed long ago. Nothing a person can still
 * see in their connected applications is touched.
 */
final class PruneMcpClientsCommand extends Command
{
    protected $signature = 'mcp:prune';

    protected $description = 'Remove unused dynamically registered MCP clients and long-dead OAuth rows';

    public function handle(): int
    {
        $cutoff = now()->subDays((int) config('extensibility.mcp.unused_client_days'));

        $clients = DB::table('oauth_clients')
            ->where('created_at', '<', $cutoff)
            ->whereNotIn('id', DB::table('oauth_access_tokens')->select('client_id'))
            ->delete();

        DB::table('oauth_auth_codes')->where('expires_at', '<', now()->subDay())->delete();

        $old = DB::table('oauth_access_tokens')->where('expires_at', '<', now()->subDays(30))->pluck('id');
        DB::table('oauth_refresh_tokens')->whereIn('access_token_id', $old)->delete();
        DB::table('oauth_access_tokens')->whereIn('id', $old)->delete();

        $this->info("Removed {$clients} unused client(s).");

        return self::SUCCESS;
    }
}
