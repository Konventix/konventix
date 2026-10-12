<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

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
