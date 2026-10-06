<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Compliance\Gdpr\GdprHandlerRegistry;
use Konventix\Identity\Events\AccountsMerged;

/*
| #285 (spec B8, C2): a module that holds a person's rows — every module
| whose GDPR handler is registered — moves them when two accounts merge,
| through `Konventix\<Module>\Listeners\Move<Module>DataOnAccountsMerged`
| registered for `AccountsMerged`. A new module with a GDPR handler and no
| such listener fails here, which is the whole point: without it the
| merge would strand that module's rows on a closed account nobody can
| reach. An exception needs a reason in the allow-list.
|
| Two legs: the GDPR registry (a module that registered a person handler)
| and the schema (a module whose table has a person column, whether or not
| it registered a handler). The schema leg is the one that cannot be
| forgotten: it reads the migrated test database.
*/

/** @return array<string, string> module => why it moves nothing */
function accountMergeCoverageAllowList(): array
{
    return [
        'extensibility' => 'api_tokens holds only issued_by_user_id / revoked_by_user_id — actor columns, which stay on a merge (spec B8 "Stay"); ReportApiTokensOnAccountsMerged lists the live ones as conflicts.',
    ];
}

/**
 * Person columns that stay on the closed account (spec B8 "Stay" list, design
 * spec Part D4), by `table.column`. One reason per entry; never add a column
 * just to make the scan pass — a column that holds a person and belongs to no
 * "Stay" rule needs a listener.
 *
 * @return array<string, string>
 */
function accountMergeSchemaAllowList(): array
{
    return [
        'api_tokens.issued_by_user_id' => 'Actor column (spec B8 Stay); ReportApiTokensOnAccountsMerged lists the live tokens as conflicts instead of moving them.',
        'api_tokens.revoked_by_user_id' => 'Actor column: records who acted, stays on the closed account (spec B8 Stay).',
        'assignments.assigned_by_user_id' => 'Actor column: records who acted, stays on the closed account (spec B8 Stay).',
        'audit_log_entries.actor_user_id' => 'The audit log is append-only evidence of who did what (spec B8 Stay).',
        'audit_log_entries.on_behalf_of_user_id' => 'The audit log is append-only evidence (spec B8 Stay).',
        'badge_issuances.issued_by_user_id' => 'Actor column: records who acted, stays on the closed account (spec B8 Stay).',
        'check_ins.actor_user_id' => 'Actor column: records who acted, stays on the closed account (spec B8 Stay).',
        'check_ins.cancelled_by_operator_user_id' => 'Actor column: records who acted, stays on the closed account (spec B8 Stay).',
        'check_ins.operator_user_id' => 'Actor column: records who acted, stays on the closed account (spec B8 Stay).',
        'community_messages.deleted_by_user_id' => 'Actor column: records who acted, stays on the closed account (spec B8 Stay).',
        'community_room_mutes.muted_by_user_id' => 'Actor column: records who acted, stays on the closed account (spec B8 Stay).',
        'community_rooms.locked_by_user_id' => 'Actor column: records who acted, stays on the closed account (spec B8 Stay).',
        'community_rooms.subject_id' => 'The room\'s subject (an event or a competition), not a person.',
        'competition_match_history.actor_user_id' => 'Actor column: records who acted, stays on the closed account (spec B8 Stay).',
        'competition_score_entries.rejected_by_user_id' => 'Actor column: records who acted, stays on the closed account (spec B8 Stay).',
        'competition_score_entries.verified_by_user_id' => 'Actor column: records who acted, stays on the closed account (spec B8 Stay).',
        'entrance_devices.created_by_user_id' => 'Actor column: records who acted, stays on the closed account (spec B8 Stay).',
        'game_ops_player_accounts.provider_user_id' => 'The game provider\'s own account id (Steam, Riot...), not a Konventix user.',
        'interaction_comments.moderated_by_user_id' => 'Actor column: records who acted, stays on the closed account (spec B8 Stay).',
        'interaction_reports.resolved_by_user_id' => 'Actor column: records who acted, stays on the closed account (spec B8 Stay).',
        'media_items.uploaded_by_user_id' => 'Actor column: ProtectedMedia keys an unattached upload on its uploader (design spec D4); an attached upload stays reachable through its owner row.',
        'policy_bindings.created_by_user_id' => 'Actor column: records who acted, stays on the closed account (spec B8 Stay).',
        'registration_entry_condition_assertions.decided_by_user_id' => 'Actor column: records who acted, stays on the closed account (spec B8 Stay).',
        'registration_quantity_reductions.reduced_by_user_id' => 'Actor column: records who acted, stays on the closed account (spec B8 Stay).',
        'registrations.approved_by_user_id' => 'Actor column: records who acted, stays on the closed account (spec B8 Stay).',
        'registrations.cancelled_by_user_id' => 'Actor column: records who acted, stays on the closed account (spec B8 Stay).',
        'registrations.rejected_by_user_id' => 'Actor column: records who acted, stays on the closed account (spec B8 Stay).',
        'social_identities.provider_user_id' => 'The identity provider\'s own account id, not a Konventix user; the sign-in method itself moves in MergeUserAccounts.',
        'support_requests.assigned_to_user_id' => 'Actor column: the desk member the thread is assigned to (spec B8 Stay: assigned_to).',
        'support_requests.subject_id' => 'A reserved reference to the record a thread is about (with subject_module), not a person.',
        'theme_fonts.uploaded_by_user_id' => 'Actor column: records who acted, stays on the closed account (spec B8 Stay).',
        'themes.created_by_user_id' => 'Actor column: records who acted, stays on the closed account (spec B8 Stay).',
        'users.merged_into_user_id' => 'The closed account\'s tombstone pointer to the survivor, written by MergeUserAccounts itself.',
    ];
}

/** @return list<string> StudlyCase module namespaces with a Move<Module>DataOnAccountsMerged listener */
function accountMergeCoverageListeningModules(): array
{
    $modules = [];

    foreach (Event::getRawListeners()[AccountsMerged::class] ?? [] as $listener) {
        $class = is_array($listener) ? ($listener[0] ?? null) : $listener;

        if (is_string($class) && preg_match('/^Konventix\\\\(\w+)\\\\Listeners\\\\Move\1DataOnAccountsMerged$/', $class, $match) === 1) {
            $modules[] = $match[1];
        }
    }

    return $modules;
}

it('moves the rows of every module that holds a person', function (): void {
    $listening = accountMergeCoverageListeningModules();
    $missing = [];

    foreach (app(GdprHandlerRegistry::class)->moduleNames() as $module) {
        if (array_key_exists($module, accountMergeCoverageAllowList())) {
            continue;
        }

        if (! in_array(Str::studly($module), $listening, true)) {
            $missing[] = $module;
        }
    }

    expect($missing)->toBe([], 'These modules have a GDPR handler but no Move<Module>DataOnAccountsMerged listener: '.implode(', ', $missing));
});

it('keeps the allow-list honest', function (): void {
    $registered = app(GdprHandlerRegistry::class)->moduleNames();
    $listening = accountMergeCoverageListeningModules();

    foreach (array_keys(accountMergeCoverageAllowList()) as $module) {
        expect(in_array($module, $registered, true))->toBeTrue("Allow-listed module {$module} no longer registers a GDPR handler: remove it from the allow-list.")
            ->and(in_array(Str::studly($module), $listening, true))->toBeFalse("Allow-listed module {$module} now has a Move listener: remove it from the allow-list.");
    }
});

it('registers each merge listener once', function (): void {
    $listening = accountMergeCoverageListeningModules();

    expect($listening)->toBe(array_values(array_unique($listening)));
});

/**
 * Every `table.column` in the migrated schema that holds a person: a
 * `user_id` / `*_user_id` / `*_user_ids` column, or one of the polymorphic
 * person keys the modules use (`recipient_id`, `holder_id`, `subject_id`,
 * `model_id`). A target column that is not a person (a comment's
 * `subject_id`) is allow-listed with that reason.
 *
 * @return list<string>
 */
function accountMergePersonColumns(): array
{
    $rows = DB::select(
        "select table_name, column_name from information_schema.columns
         where table_schema = current_schema()
           and (column_name ~ '(^|_)user_ids?$' or column_name in ('recipient_id', 'holder_id', 'subject_id', 'model_id'))
         order by table_name, column_name"
    );

    return array_map(static fn (object $row): string => $row->table_name.'.'.$row->column_name, $rows);
}

/**
 * table => StudlyCase module that owns it, read from the `Schema::create()`
 * calls in each module's migrations. The permission tables live in the app's
 * own migrations and belong to Identity.
 *
 * @return array<string, string>
 */
function accountMergeTableOwners(): array
{
    $owners = ['model_has_roles' => 'Identity', 'model_has_permissions' => 'Identity'];

    foreach (glob(base_path('app-modules/*/database/migrations/*.php')) ?: [] as $file) {
        $module = Str::studly(basename(dirname($file, 3)));

        if (preg_match_all("/Schema::create\\(\\s*'(\\w+)'/", (string) file_get_contents($file), $matches) > 0) {
            foreach ($matches[1] as $table) {
                $owners[$table] = $module;
            }
        }
    }

    return $owners;
}

/** The source of every merge listener a module registers (`src/Listeners/*` that names `AccountsMerged`). */
function accountMergeListenerSource(string $studlyModule): string
{
    $source = '';
    $directory = base_path('app-modules/'.Str::kebab($studlyModule).'/src/Listeners');

    foreach (glob($directory.'/*.php') ?: [] as $file) {
        $contents = (string) file_get_contents($file);

        if (str_contains($contents, 'AccountsMerged')) {
            $source .= $contents;
        }
    }

    return $source;
}

it('moves every person column in the schema, or names why it stays', function (): void {
    $listening = accountMergeCoverageListeningModules();
    $owners = accountMergeTableOwners();
    $allowed = accountMergeSchemaAllowList();
    $offenders = [];

    foreach (accountMergePersonColumns() as $tableColumn) {
        if (array_key_exists($tableColumn, $allowed)) {
            continue;
        }

        [$table, $column] = explode('.', $tableColumn, 2);
        $module = $owners[$table] ?? null;

        if ($module === null) {
            $offenders[] = $tableColumn.' (no module migration creates this table: map it, or allow-list it with a reason)';

            continue;
        }

        if (! in_array($module, $listening, true)) {
            $offenders[] = $tableColumn.' ('.$module.' registers no Move'.$module.'DataOnAccountsMerged)';

            continue;
        }

        // A registered listener is not a moved column: the listener has to name it.
        if (! str_contains(accountMergeListenerSource($module), "'".$column."'")) {
            $offenders[] = $tableColumn.' ('.$module.'\'s merge listener never names "'.$column.'")';
        }
    }

    expect($offenders)->toBe([], "A person column that no merge listener moves and that is not allow-listed as staying (#285):\n  ".implode("\n  ", $offenders));
});

it('keeps the schema allow-list honest', function (): void {
    $present = accountMergePersonColumns();
    $stale = array_values(array_diff(array_keys(accountMergeSchemaAllowList()), $present));

    expect($stale)->toBe([], 'These allow-listed columns no longer exist as a person column; remove them: '.implode(', ', $stale));
});
