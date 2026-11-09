<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * #752: a single-column foreign key whose column leads no index makes every
 * delete from the parent table scan the child table, once per deleted parent
 * row. The showcase purge's `delete from admissions` cascaded into
 * `admission_event_presence.admission_id` that way and ran into the CI
 * statement timeout.
 *
 * Plain btree indexes, no CONCURRENTLY (a migration runs in a transaction).
 * They are small tables on a real instance, so the lock is held for
 * milliseconds. The `brand_id` columns are left out on purpose: a brand is
 * deleted rarely, and `tests/Feature/ForeignKeyIndexTest.php` names them.
 */
return new class extends Migration
{
    /**
     * Default Laravel index names (`<table>_<column>_index`), except where
     * the default is longer than PostgreSQL's 63 bytes: that one is named
     * here and the guard test knows it.
     *
     * @var array<string, array<string, string|null>>
     */
    private const array INDEXES = [
        'admission_event_presence' => ['admission_id' => null],
        'admission_label_stations' => ['checkpoint_id' => null, 'lane_id' => null],
        'agenda_competition_entries' => ['track_id' => null],
        'agenda_items' => ['location_id' => null, 'track_id' => null],
        'assignments' => ['shift_id' => null],
        'brand_menu_items' => ['parent_id' => null, 'static_page_id' => null],
        'brands' => ['default_theme_id' => null, 'favicon_media_id' => null, 'logo_dark_media_id' => null, 'logo_media_id' => null, 'operator_id' => null],
        'check_ins' => ['device_id' => null],
        'competition_matches' => ['winner_entrant_id' => null],
        'competition_score_entries' => ['entrant_id' => null],
        'competition_standings' => ['competition_id' => null, 'entrant_id' => null],
        'competitions' => ['discipline_id' => null],
        'consents' => ['policy_version_id' => null],
        'credit_note_lines' => ['credit_note_id' => null, 'order_line_id' => null],
        'credit_notes' => ['invoice_id' => null, 'order_id' => null],
        'data_subject_requests' => ['consent_id' => null],
        'entrance_devices' => ['checkpoint_id' => null, 'lane_id' => null],
        'entrants' => ['competition_team_id' => null],
        'event_venues' => ['venue_id' => null],
        'galleries' => ['cover_image_id' => null],
        'game_ops_deployments' => ['static_server_id' => null],
        'game_ops_match_sessions' => ['game_id' => null, 'game_mode_id' => null],
        'game_ops_static_servers' => ['game_id' => null],
        'invitation_tokens' => ['registration_type_id' => null],
        'invoices' => ['order_id' => null],
        'match_result_reports' => ['entrant_id' => null],
        'match_slots' => ['entrant_id' => null],
        'messaging_chain_stage_groups' => ['group_id' => null],
        'model_has_permissions' => ['permission_id' => null],
        'model_has_roles' => ['role_id' => null],
        'products' => ['category_id' => null],
        'quota_supply_change_receipts' => ['quota_id' => null],
        'registration_entry_condition_assertions' => ['entry_condition_id' => 'reg_entry_condition_assertions_entry_condition_id_index'],
        'registration_quantity_reductions' => ['registration_id' => null],
        'registration_type_entry_condition' => ['entry_condition_id' => null],
        'registration_type_quota' => ['quota_id' => null],
        'registration_types' => ['alternative_registration_type_id' => null],
        'resources' => ['resource_type_id' => null],
        'role_has_permissions' => ['role_id' => null],
        'shifts' => ['team_id' => null],
        'support_escalation_stage_groups' => ['group_id' => null],
    ];

    public function up(): void
    {
        // As the 0.24.0 index migrations: give up after 5 s for a table's lock
        // rather than stall the site; LOCAL to this migration's transaction.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
        }

        foreach (self::INDEXES as $table => $columns) {
            Schema::table($table, function (Blueprint $blueprint) use ($columns): void {
                foreach ($columns as $column => $name) {
                    $blueprint->index($column, $name);
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => $columns) {
            Schema::table($table, function (Blueprint $blueprint) use ($table, $columns): void {
                foreach ($columns as $column => $name) {
                    $blueprint->dropIndex($name ?? "{$table}_{$column}_index");
                }
            });
        }
    }
};
