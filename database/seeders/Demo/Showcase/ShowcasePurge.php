<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Caching\InvalidateBrandCache;
use Konventix\Platform\Jobs\PurgeBrandMedia;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Operators\ConsoleShellCache;
use Konventix\Platform\Storage\DiskResolver;
use Laravel\Pennant\Feature;
use LogicException;
use Spatie\Permission\PermissionRegistrar;
use Throwable;

/**
 * `konventix:seed --showcase --reset` (D-DEMO-07): removes the showcase
 * brand and everything that belongs to it, so the seed after it starts from
 * the instance as it was before the showcase ever ran. Built after the
 * staging run of 2026-10-26 died half way (D-DEMO-08) and a re-run, which
 * skips existing events, could not finish it.
 *
 * What belongs to the showcase is found from the schema, not from a list of
 * modules' tables that would rot with the next migration:
 *
 * 1. The seed ids: the `demo` brand and every showcase account
 *    (`@demo.konventix.invalid`, the personas and the bulk members).
 * 2. The closure: a row belongs to the showcase when one of its ULID
 *    columns holds a showcase id — `brand_id`, `event_id`, `user_id` and
 *    every other reference column, a read model keyed by the account's own
 *    ULID (`admission_people.id`), the `*_id` half of a polymorphic pair (a
 *    ULID names one row in the whole database, so the `*_type` half is not
 *    needed to recognise it), Spatie's `model_has_roles.model_id` and its
 *    team column. Such a row's own id becomes a showcase id, and the scan
 *    repeats until a pass adds nothing: the brand's events, their
 *    registrations, those registrations' admissions, the admissions'
 *    check-ins, an order's lines, a match's slots, a read model in another
 *    module keyed by any of those. Pennant's feature rows are found by their
 *    serialized scope (`Brand|<ulid>`), the one reference that is not a
 *    column of its own.
 * 3. What stays outside: every other brand and its events, the operator,
 *    the operator's own settings and every account outside the showcase.
 *    An operator setting is a row of a table with an `operator_id` and no
 *    brand column (API tokens, settlement and bookkeeping settings, support
 *    escalation) or a brand-less row of a table with a nullable `brand_id`
 *    (the operator-wide footer, the operator's legal texts, the theme
 *    catalogue, operator roles, retention rules, login providers), except
 *    the tables of records in {@see self::OPERATOR_RECORDS}. Their ids never
 *    become showcase ids, so the closure never walks from a showcase row
 *    into them.
 * 4. Refusals, before anything is deleted: a showcase row that also
 *    references another brand or another brand's event is shared data, and
 *    deleting it would change the other side too (a showcase account
 *    enrolled on another brand); so is a relation row that makes a showcase
 *    account part of an operator setting (a member of an escalation group),
 *    and a row that is itself outside. The run stops and names the tables;
 *    nothing is deleted. So does an account outside the showcase that
 *    references a showcase row (`users.merged_into_user_id`): accounts
 *    outside the showcase are never deleted. A showcase row that only points
 *    at an operator setting is a record of its own and goes: a showcase
 *    account's consent to the operator's terms.
 *
 * A row of the brand that names an account outside the showcase is the
 * brand's own record of that person — an orga member's membership, the Brand
 * Admin role on the demo team, a test purchase, a support reply — and goes
 * with the brand; the account itself stays. The summary lists who held a
 * role there, so the operator can grant it again on the new brand.
 *
 * Not scanned: framework tables (migrations, cache, queue, Pulse, Telescope,
 * stored health results) and JSON payloads. A showcase id that appears only
 * inside the JSON or text of a row that is not the showcase's — an audit
 * entry of another brand naming a showcase account in its context, a queued
 * job's payload, a console favorite's URL — stays: it is history or a
 * pointer that leads nowhere once the rows are gone, and rewriting another
 * brand's history is not the reset's to do.
 *
 * The rows go in one transaction, children before parents along the foreign
 * keys, a table whose delete still trips a foreign key retried after the
 * others (behind a savepoint). Deletes are plain SQL: there is no Action for
 * removing a brand and its people, and the model events a per-row delete
 * would fire are exactly what must not run here. The platform's own clean-up
 * follows the commit: `PurgeBrandMedia` (the job a deleted brand dispatches)
 * deletes the brand's media prefix, the brand and host-map cache versions,
 * the console shell, Pennant's and Spatie's in-process caches are bumped. A
 * data export archive of a showcase account is deleted from its disk the way
 * Compliance's retention purge deletes an expired one. Invoice and
 * credit-note PDFs stay where they are, as for any deleted brand (ADR-0031,
 * `PurgeBrandMedia`): they are counted, not deleted. The brand theme's
 * stylesheet lives on its row and goes with it; the compiled copy cached
 * under the theme's id is never asked for again.
 *
 * Postgres only, like the application (temporary tables, `::text` casts).
 */
final class ShowcasePurge
{
    /** The showcase ids, grown by the closure. */
    private const string IDS = 'showcase_purge_ids';

    /** Ids the closure never takes, with what they are. */
    private const string OUTSIDE = 'showcase_purge_outside';

    /** @var list<string> written by the framework, never by the showcase */
    private const array SKIPPED_TABLES = ['migrations', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'health_check_result_history_items'];

    /** @var list<string> */
    private const array SKIPPED_PREFIXES = ['pulse_', 'telescope_'];

    /**
     * Tables whose rows without a brand are records about people, not the
     * operator's settings: an audit entry, a data subject request, a push
     * subscription, an external reference, an OIDC role grant. A showcase
     * account's go with it. Every other table with a nullable `brand_id`
     * holds operator-wide settings in its brand-less rows (the operator's
     * legal texts, the theme catalogue, operator roles, retention rules,
     * login providers), and a table that joins later is one too until it is
     * named here: the reset then refuses and names it rather than deleting.
     *
     * @var list<string>
     */
    private const array OPERATOR_RECORDS = ['audit_log_entries', 'console_oidc_role_grants', 'data_subject_requests', 'external_references', 'messaging_push_subscriptions'];

    /** @var list<string> kinds of {@see self::OUTSIDE} no showcase row may reference */
    private const array SHARED_KINDS = ['brand', 'event'];

    /** SQLSTATE foreign_key_violation. */
    private const string FOREIGN_KEY_VIOLATION = '23503';

    public function __construct(
        private readonly DiskResolver $disks,
        private readonly InvalidateBrandCache $brandCache,
        private readonly ConsoleShellCache $consoleShell,
        private readonly PermissionRegistrar $permissions,
        private readonly BrandContext $brandContext,
    ) {}

    /**
     * @throws ShowcaseRefused when a showcase row is shared with something outside it
     */
    public function purge(Brand $brand): ShowcasePurgeResult
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            throw new ShowcaseRefused('--reset needs PostgreSQL, the database Konventix runs on.');
        }

        $started = hrtime(true);
        $brandId = (string) $brand->getKey();

        if ($this->brandContext->id() === $brandId) {
            $this->brandContext->forget();
        }

        $tables = $this->tables();

        /** @var array{rows: array<string, int>, mediaDisks: list<string>, archives: list<array{string, string}>, keptDocuments: int, rolesLost: list<string>} $removed */
        $removed = DB::transaction(fn (): array => $this->deleteRows($brandId, $tables));

        $files = $this->deleteFiles($brandId, $removed['mediaDisks'], $removed['archives']);
        $this->forgetCaches($brand);

        return new ShowcasePurgeResult(
            brandId: $brandId,
            brandName: (string) $brand->name,
            rows: $removed['rows'],
            accounts: $removed['rows']['users'] ?? 0,
            files: $files,
            keptDocuments: $removed['keptDocuments'],
            rolesLost: $removed['rolesLost'],
            seconds: (hrtime(true) - $started) / 1e9,
        );
    }

    /**
     * Every table the reset scans, with its reference columns (ULID-typed,
     * or a text `*_id` long enough to hold one, like the audit log's
     * `actor_id`) and the tables its foreign keys point at.
     *
     * @return array<string, array{references: list<string>, columns: list<string>, ulidId: bool, brandNullable: bool, parents: list<string>}>
     */
    private function tables(): array
    {
        $schema = (string) DB::scalar('select current_schema()');
        $tables = [];

        foreach (Schema::getTables() as $table) {
            $name = (string) $table['name'];

            if (($table['schema'] ?? $schema) !== $schema || in_array($name, [...self::SKIPPED_TABLES, self::IDS, self::OUTSIDE], true)) {
                continue;
            }

            foreach (self::SKIPPED_PREFIXES as $prefix) {
                if (str_starts_with($name, $prefix)) {
                    continue 2;
                }
            }

            $columns = Schema::getColumns($name);
            $references = [];
            $ulidId = false;
            $brandNullable = false;

            foreach ($columns as $column) {
                $type = strtolower((string) $column['type']);
                $isUlid = in_array($type, ['character(26)', 'char(26)'], true);
                $brandNullable = $brandNullable || ($column['name'] === 'brand_id' && (bool) $column['nullable']);
                $column = (string) $column['name'];

                if ($isUlid || $this->isTextIdColumn($column, $type)) {
                    $references[] = $column;
                }

                $ulidId = $ulidId || ($column === 'id' && $isUlid);
            }

            if ($references === []) {
                continue;
            }

            $tables[$name] = [
                'references' => $references,
                'columns' => array_values(array_map(static fn (array $column): string => (string) $column['name'], $columns)),
                'ulidId' => $ulidId,
                'brandNullable' => $brandNullable,
                'parents' => array_values(array_unique(array_map(
                    static fn (array $key): string => (string) $key['foreign_table'],
                    Schema::getForeignKeys($name),
                ))),
            ];
        }

        return $tables;
    }

    private function isTextIdColumn(string $column, string $type): bool
    {
        if ($column !== 'id' && ! str_ends_with($column, '_id')) {
            return false;
        }

        if (! str_starts_with($type, 'character varying') && ! str_starts_with($type, 'varchar') && $type !== 'text') {
            return false;
        }

        return preg_match('/\((\d+)\)/', $type, $length) !== 1 || (int) $length[1] >= 26;
    }

    /**
     * The database half, inside one transaction.
     *
     * @param  array<string, array{references: list<string>, columns: list<string>, ulidId: bool, brandNullable: bool, parents: list<string>}>  $tables
     * @return array{rows: array<string, int>, mediaDisks: list<string>, archives: list<array{string, string}>, keptDocuments: int, rolesLost: list<string>}
     */
    private function deleteRows(string $brandId, array $tables): array
    {
        $this->createWorkTables();
        $this->markOutside($brandId, $tables);
        $this->seedIds($brandId);
        $this->close($tables);
        $this->refuseShared($tables);

        $rows = [];

        foreach ($tables as $name => $table) {
            $count = (int) DB::scalar(sprintf('select count(*) from %s as t where %s', $this->table($name), $this->referencesShowcase($table['references'])));

            if ($count > 0) {
                $rows[$name] = $count;
            }
        }

        $features = $this->featureRows();

        if ($features !== []) {
            $rows[$this->featuresTable()] = count($features);
        }

        $removed = [
            'rows' => $rows,
            'mediaDisks' => $this->mediaDisks($brandId),
            'archives' => $this->exportArchives($tables),
            'keptDocuments' => $this->keptDocuments($tables, $rows),
            'rolesLost' => $this->rolesLost($brandId),
        ];

        $this->deleteInOrder(array_values(array_diff(array_keys($rows), [$this->featuresTable()])), $tables);

        if ($features !== []) {
            DB::table($this->featuresTable())->whereIn('id', $features)->delete();
        }

        $this->dropWorkTables();

        ksort($removed['rows']);

        return $removed;
    }

    private function createWorkTables(): void
    {
        $this->dropWorkTables();

        DB::statement(sprintf('create temporary table %s (id char(26) primary key) on commit drop', self::IDS));
        DB::statement(sprintf('create temporary table %s (id text primary key, kind text not null, label text not null) on commit drop', self::OUTSIDE));
    }

    private function dropWorkTables(): void
    {
        DB::statement(sprintf('drop table if exists %s, %s', self::IDS, self::OUTSIDE));
    }

    /**
     * What the closure never takes: the other brands and their events, the
     * operator and its own settings, the accounts outside the showcase. An
     * operator setting is a row of a table with an `operator_id` and no
     * brand column, or a brand-less row of a table with a nullable
     * `brand_id` that is not {@see self::OPERATOR_RECORDS}.
     *
     * @param  array<string, array{references: list<string>, columns: list<string>, ulidId: bool, brandNullable: bool, parents: list<string>}>  $tables
     */
    private function markOutside(string $brandId, array $tables): void
    {
        $insert = fn (string $select, array $bindings = []): int => DB::affectingStatement(
            sprintf('insert into %s (id, kind, label) %s on conflict do nothing', self::OUTSIDE, $select),
            $bindings,
        );

        $insert("select id::text, 'brand', 'brand ' || slug from brands where id <> ?", [$brandId]);
        $insert("select e.id::text, 'event', 'event ' || e.slug || ' of brand ' || coalesce(b.slug, '?') from events as e left join brands as b on b.id = e.brand_id where e.brand_id is distinct from ?", [$brandId]);
        $insert("select id::text, 'operator', 'the operator' from operators");
        $insert("select id::text, 'account', 'account ' || email from users where lower(email) not like ?", ['%@'.Persona::EMAIL_DOMAIN]);

        foreach ($tables as $name => $table) {
            if ($name === 'brands' || ! $table['ulidId']) {
                continue;
            }

            $where = match (true) {
                ! in_array('brand_id', $table['columns'], true) => in_array('operator_id', $table['columns'], true) ? '' : null,
                $table['brandNullable'] && ! in_array($name, self::OPERATOR_RECORDS, true) => ' where brand_id is null',
                default => null,
            };

            if ($where !== null) {
                $insert(sprintf("select id::text, 'setting', ? from %s%s", $this->table($name), $where), ["the operator setting {$name}"]);
            }
        }
    }

    private function seedIds(string $brandId): void
    {
        DB::table(self::IDS)->insert(['id' => $brandId]);
        DB::affectingStatement(
            sprintf('insert into %s (id) select id::text from users where lower(email) like ? on conflict do nothing', self::IDS),
            ['%@'.Persona::EMAIL_DOMAIN],
        );
    }

    /**
     * Grows the showcase ids to a fixpoint. Parents first along the foreign
     * keys, so most of the tree arrives in the first pass; references
     * without a foreign key (across modules, ADR-0014) take the passes
     * after it.
     *
     * @param  array<string, array{references: list<string>, columns: list<string>, ulidId: bool, brandNullable: bool, parents: list<string>}>  $tables
     */
    private function close(array $tables): void
    {
        $growing = array_filter(
            array_reverse($this->deletionOrder(array_keys($tables), $tables)),
            fn (string $name): bool => $tables[$name]['ulidId'] && array_diff($tables[$name]['references'], ['id']) !== [],
        );

        do {
            $added = 0;

            foreach ($growing as $name) {
                $added += DB::affectingStatement(sprintf(
                    'insert into %1$s (id) select t.id::text from %2$s as t where %3$s and not exists (select 1 from %4$s as o where o.id = t.id::text) on conflict do nothing',
                    self::IDS,
                    $this->table($name),
                    $this->referencesShowcase($tables[$name]['references']),
                    self::OUTSIDE,
                ));
            }
        } while ($added > 0);
    }

    /**
     * Stops before anything is deleted when a showcase row is shared with
     * something outside it: a row that references another brand or another
     * brand's event; a row that is itself outside (another brand or event,
     * an operator setting, and in `users`/`operators` an account outside the
     * showcase or the operator); and a pure relation row (no id of its own)
     * that ties a showcase row to an operator setting, because it is part of
     * that setting — a member of an escalation group. A row with an id of
     * its own that only points at an operator setting is a record of its
     * own and goes with the showcase: a showcase account's consent to the
     * operator's terms, an audit entry naming it.
     *
     * @param  array<string, array{references: list<string>, columns: list<string>, ulidId: bool, brandNullable: bool, parents: list<string>}>  $tables
     *
     * @throws ShowcaseRefused
     */
    private function refuseShared(array $tables): void
    {
        $shared = [];

        foreach ($tables as $name => $table) {
            $ownRowKinds = [...self::SHARED_KINDS, 'setting', ...(in_array($name, ['users', 'operators'], true) ? ['account', 'operator'] : [])];
            $referenceKinds = $table['ulidId'] ? self::SHARED_KINDS : [...self::SHARED_KINDS, 'setting'];
            $outside = implode(' or ', array_map(
                fn (string $column): string => sprintf(
                    't.%s::text in (select id from %s where kind in (%s))',
                    $this->column($column),
                    self::OUTSIDE,
                    $this->quoted($column === 'id' ? $ownRowKinds : $referenceKinds),
                ),
                $table['references'],
            ));

            $hits = DB::select(sprintf(
                'select %s from %s as t where %s and (%s) limit 5',
                implode(', ', array_map(fn (string $column): string => 't.'.$this->column($column), $table['references'])),
                $this->table($name),
                $this->referencesShowcase($table['references']),
                $outside,
            ));

            if ($hits === []) {
                continue;
            }

            $values = array_values(array_unique(array_filter(array_merge(...array_map(
                static fn (object $row): array => array_map(static fn (mixed $value): string => trim((string) $value), array_values((array) $row)),
                $hits,
            )))));

            $labels = DB::table(self::OUTSIDE)->whereIn('id', $values)->orderBy('label')->pluck('label')->unique()->all();
            $count = (int) DB::scalar(sprintf('select count(*) from %s as t where %s and (%s)', $this->table($name), $this->referencesShowcase($table['references']), $outside));

            $shared[] = sprintf('%s: %d row(s), also of %s', $name, $count, implode(', ', $labels));
        }

        if ($shared !== []) {
            throw new ShowcaseRefused(sprintf(
                "--reset stops, nothing was deleted: these rows belong to the showcase and to something outside it, and deleting them would change that too.\n  %s\nRemove the showcase account from there (or the row by hand) and run --reset again.",
                implode("\n  ", $shared),
            ));
        }
    }

    /**
     * Pennant's rows scoped to a showcase id: the scope is serialized
     * (`<model class>|<ulid>`), not a column of its own.
     *
     * @return list<int>
     */
    private function featureRows(): array
    {
        if (! Schema::hasTable($this->featuresTable())) {
            return [];
        }

        return array_values(DB::table($this->featuresTable())
            ->whereRaw(sprintf(
                "(scope in (select id from %1\$s) or (position('|' in scope) > 0 and split_part(scope, '|', 2) in (select id from %1\$s)))",
                self::IDS,
            ))
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all());
    }

    private function featuresTable(): string
    {
        return (string) config('pennant.stores.database.table', 'features');
    }

    /**
     * The disks the brand's media lives on, read while its rows exist — what
     * the brand's own `deleting` hook collects for `PurgeBrandMedia`.
     *
     * @return list<string>
     */
    private function mediaDisks(string $brandId): array
    {
        return array_values(array_map(
            static fn (mixed $disk): string => (string) $disk,
            MediaItem::withoutBrandScope()->where('brand_id', $brandId)->distinct()->pluck('disk')->all(),
        ));
    }

    /**
     * The data export archives of showcase rows (Compliance's
     * `archive_disk`/`archive_path`, ADR-0050).
     *
     * @param  array<string, array{references: list<string>, columns: list<string>, ulidId: bool, brandNullable: bool, parents: list<string>}>  $tables
     * @return list<array{string, string}>
     */
    private function exportArchives(array $tables): array
    {
        $table = $tables['data_subject_requests'] ?? null;

        if ($table === null || array_diff(['archive_disk', 'archive_path'], $table['columns']) !== []) {
            return [];
        }

        return array_values(array_map(
            static fn (object $row): array => [(string) ((array) $row)['archive_disk'], (string) ((array) $row)['archive_path']],
            DB::select(sprintf(
                'select t.archive_disk, t.archive_path from %s as t where %s and t.archive_path is not null and t.archive_disk is not null',
                $this->table('data_subject_requests'),
                $this->referencesShowcase($table['references']),
            )),
        ));
    }

    /**
     * Archived invoice and credit-note PDFs of showcase rows, which stay on
     * their disk (ADR-0031).
     *
     * @param  array<string, array{references: list<string>, columns: list<string>, ulidId: bool, brandNullable: bool, parents: list<string>}>  $tables
     * @param  array<string, int>  $rows
     */
    private function keptDocuments(array $tables, array $rows): int
    {
        $kept = 0;

        foreach (array_keys($rows) as $name) {
            if (! isset($tables[$name]) || ! in_array('document_path', $tables[$name]['columns'], true)) {
                continue;
            }

            $kept += (int) DB::scalar(sprintf(
                'select count(*) from %s as t where %s and t.document_path is not null',
                $this->table($name),
                $this->referencesShowcase($tables[$name]['references']),
            ));
        }

        return $kept;
    }

    /**
     * Accounts outside the showcase holding a role on the brand, "email
     * (Role, Role)": the brand goes, so the operator grants them again on
     * the new one.
     *
     * @return list<string>
     */
    private function rolesLost(string $brandId): array
    {
        $roles = (string) config('permission.table_names.roles', 'roles');
        $assignments = (string) config('permission.table_names.model_has_roles', 'model_has_roles');
        $team = (string) config('permission.column_names.team_foreign_key', 'brand_id');
        $key = (string) config('permission.column_names.model_morph_key', 'model_id');

        $held = DB::table("{$assignments} as m")
            ->join("{$roles} as r", 'r.id', '=', 'm.role_id')
            ->join('users as u', 'u.id', '=', "m.{$key}")
            ->where("r.{$team}", $brandId)
            ->whereRaw(sprintf("u.id::text in (select id from %s where kind = 'account')", self::OUTSIDE))
            ->orderBy('u.email')
            ->orderBy('r.name')
            ->get(['u.email', 'r.name']);

        return array_values($held->groupBy('email')
            ->map(static fn ($rows, string $email): string => sprintf('%s (%s)', $email, $rows->pluck('name')->implode(', ')))
            ->all());
    }

    /**
     * Deletes the showcase rows of every table, children before parents; a
     * table whose delete still trips a foreign key (a cycle the order could
     * not break) is rolled back to its savepoint and tried again after the
     * others.
     *
     * @param  list<string>  $names
     * @param  array<string, array{references: list<string>, columns: list<string>, ulidId: bool, brandNullable: bool, parents: list<string>}>  $tables
     */
    private function deleteInOrder(array $names, array $tables): void
    {
        $pending = $this->deletionOrder($names, $tables);

        while ($pending !== []) {
            $failed = [];
            $lastError = null;

            foreach ($pending as $name) {
                try {
                    DB::transaction(fn (): int => DB::delete(sprintf(
                        'delete from %s as t where %s',
                        $this->table($name),
                        $this->referencesShowcase($tables[$name]['references']),
                    )));
                } catch (QueryException $exception) {
                    if ((string) $exception->getCode() !== self::FOREIGN_KEY_VIOLATION) {
                        throw $exception;
                    }

                    $failed[] = $name;
                    $lastError = $exception;
                }
            }

            if ($failed !== [] && count($failed) === count($pending)) {
                throw new LogicException('The showcase reset could not delete '.implode(', ', $failed).' in any order.', previous: $lastError);
            }

            $pending = $failed;
        }
    }

    /**
     * Children before parents along the foreign keys among `$names`; a cycle
     * is broken at the table the fewest pending tables still point at.
     *
     * @param  list<string>  $names
     * @param  array<string, array{references: list<string>, columns: list<string>, ulidId: bool, brandNullable: bool, parents: list<string>}>  $tables
     * @return list<string>
     */
    private function deletionOrder(array $names, array $tables): array
    {
        sort($names);
        $pending = array_fill_keys($names, true);
        $order = [];

        while ($pending !== []) {
            $children = array_fill_keys(array_keys($pending), 0);

            foreach (array_keys($pending) as $child) {
                foreach ($tables[$child]['parents'] ?? [] as $parent) {
                    if ($parent !== $child && isset($children[$parent])) {
                        $children[$parent]++;
                    }
                }
            }

            $ready = array_keys(array_filter($children, static fn (int $count): bool => $count === 0));

            if ($ready === []) {
                asort($children);
                $ready = [array_key_first($children)];
            }

            foreach ($ready as $name) {
                $order[] = $name;
                unset($pending[$name]);
            }
        }

        return $order;
    }

    /**
     * After the commit, through the platform's own clean-up: the brand's
     * media prefix (`PurgeBrandMedia`) and the export archives. A file that
     * cannot be deleted is reported and left; the rows are gone either way.
     *
     * @param  list<string>  $mediaDisks
     * @param  list<array{string, string}>  $archives
     */
    private function deleteFiles(string $brandId, array $mediaDisks, array $archives): int
    {
        $deleted = 0;

        foreach ($mediaDisks as $disk) {
            try {
                if ($this->disks->exists($disk)) {
                    $deleted += count($this->disks->filesystem($disk)->allFiles($brandId));
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        if ($mediaDisks !== []) {
            PurgeBrandMedia::dispatchSync($brandId, $mediaDisks);
        }

        foreach ($archives as [$disk, $path]) {
            try {
                if (Storage::disk($disk)->exists($path) && Storage::disk($disk)->delete($path)) {
                    $deleted++;
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $deleted;
    }

    /**
     * Plain deletes fire no model event, so the invalidation the observers
     * would have done is done here (`InvalidateBrandCache`'s entry points for
     * query-builder deletes): the brand's cache version, the global host map
     * (its hosts are gone), the operator's console shell lists, and the
     * in-process caches of Pennant and Spatie.
     */
    private function forgetCaches(Brand $brand): void
    {
        $this->brandCache->brandChanged((string) $brand->getKey());
        $this->brandCache->hostsChanged();
        $this->consoleShell->bumpOperators([(string) $brand->operator_id]);
        Feature::flushCache();
        $this->permissions->forgetCachedPermissions();
    }

    /**
     * `t.<column> in (showcase ids) or …` over the reference columns. The
     * reference columns are ULID (`char(26)`) or text, and the showcase ids
     * are `char(26)` too, so the comparison needs no cast on the column and
     * an index on it can be used (#752); a text column compares as text.
     *
     * @param  list<string>  $columns
     */
    private function referencesShowcase(array $columns): string
    {
        return '('.implode(' or ', array_map(
            fn (string $column): string => sprintf('t.%s in (select id from %s)', $this->column($column), self::IDS),
            $columns,
        )).')';
    }

    private function table(string $name): string
    {
        return DB::getQueryGrammar()->wrapTable($name);
    }

    private function column(string $name): string
    {
        return DB::getQueryGrammar()->wrap($name);
    }

    /**
     * @param  list<string>  $values
     */
    private function quoted(array $values): string
    {
        return implode(', ', array_map(static fn (string $value): string => DB::getPdo()->quote($value), $values));
    }
}
