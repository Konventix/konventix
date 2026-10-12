<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The 0.24.0 migration creates `pg_stat_statements` where the server ships
 * it (spec §2). The dev stack's and CI's Postgres images both do, so after
 * RefreshDatabase's migrate:fresh the extension is there and the schema still
 * resolves unqualified names to `public` without the old `search_path` SET.
 */
it('has pg_stat_statements once the migrations ran', function (): void {
    $available = DB::selectOne("select 1 as ok from pg_available_extensions where name = 'pg_stat_statements'");

    if ($available === null) {
        $this->markTestSkipped('this Postgres server does not ship pg_stat_statements');
    }

    expect(DB::selectOne("select 1 as ok from pg_extension where extname = 'pg_stat_statements'"))->not->toBeNull();
});

it('resolves unqualified names to the public schema without a search_path setting', function (): void {
    expect(DB::selectOne('select current_schema() as name')->name)->toBe('public');
});

it('skips the extension with a warning for ops when the role may not create it', function (): void {
    $superuser = DB::selectOne('select rolsuper as yes from pg_roles where rolname = current_user');
    $available = DB::selectOne("select 1 as ok from pg_available_extensions where name = 'pg_stat_statements'");

    if ($superuser?->yes !== true || $available === null) {
        $this->markTestSkipped('needs a superuser connection and a server that ships pg_stat_statements');
    }

    Log::spy();

    // Everything below runs inside RefreshDatabase's transaction and is rolled
    // back with it: the dropped extension, the role and the role switch.
    $role = 'kvx_no_super_'.bin2hex(random_bytes(4));
    DB::statement('drop extension if exists pg_stat_statements');
    DB::statement("create role {$role} nosuperuser");
    DB::statement("set local role {$role}");

    $migration = require base_path('app-modules/platform/database/migrations/2026_10_12_000000_create_pg_stat_statements_extension.php');
    $migration->up();

    DB::statement('reset role');

    expect(DB::selectOne("select 1 as ok from pg_extension where extname = 'pg_stat_statements'"))->toBeNull();

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => str_contains($message, 'only a superuser') && $context['sqlstate'] === '42501')
        ->once();
});
