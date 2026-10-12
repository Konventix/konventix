<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    /**
     * `pg_stat_statements` for the slow-query work of 0.24.0 (spec §2): the
     * cluster preloads the library through its CNPG parameters, this makes the
     * views queryable in the application's database.
     *
     * It must never fail a deploy. A server without the extension's files is
     * skipped, one that already has it is left alone, and a role that may not
     * create it is skipped too, with a warning: `pg_stat_statements` is not a
     * trusted extension, so only a superuser can create it — the CNPG
     * application owner cannot, even though it owns the database. On the
     * cluster it is the operator's to create, through the `extensions` of the
     * CNPG `Database` resource. The statement runs inside a savepoint, so the
     * refusal rolls back only itself and the surrounding migration
     * transaction carries on.
     */
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $available = DB::selectOne("select 1 as ok from pg_available_extensions where name = 'pg_stat_statements'");
        $installed = DB::selectOne("select 1 as ok from pg_extension where extname = 'pg_stat_statements'");

        if ($available === null || $installed !== null) {
            return;
        }

        try {
            DB::transaction(function (): void {
                DB::statement('create extension if not exists pg_stat_statements');
            });
        } catch (QueryException $exception) {
            // 42501 insufficient_privilege: the operator creates it instead.
            if ($exception->getCode() !== '42501') {
                throw $exception;
            }

            Log::warning('pg_stat_statements was not created: only a superuser may create it. Operations must create the extension (CNPG Database resource, spec.extensions) for the slow-query views.', [
                'sqlstate' => $exception->getCode(),
            ]);
        }
    }

    /**
     * Left in place: other tools (the cluster's own monitoring) may read it.
     */
    public function down(): void {}
};
