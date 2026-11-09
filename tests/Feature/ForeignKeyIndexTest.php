<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

/**
 * #752: deleting a parent row scans the whole child table once per row when
 * the child's foreign key column leads no index. The showcase purge's delete
 * from `admissions` did exactly that on `admission_event_presence` and ran
 * into the CI statement timeout.
 *
 * Every single-column foreign key needs an index that starts with its column,
 * or a reason to go without. The only reason so far is `brand_id`: a brand is
 * deleted rarely (the showcase purge removes the brand's rows table by table,
 * before the brand itself), and these tables are scanned by the brand scope
 * through a composite index of another leading column or are small. Those
 * tables are listed here, so a new one has to be added on purpose.
 */
const FOREIGN_KEYS_WITHOUT_INDEX_ALLOWED = [
    'admission_badge_settings', 'admission_checkpoint_lanes', 'admission_claim_links', 'admission_event_presence',
    'admission_label_jobs', 'admission_registration_seats', 'admission_registration_summaries', 'admission_seats',
    'agenda_competition_entries', 'agenda_items', 'badge_issuances', 'brand_domains', 'cart_coupon_codes', 'cart_lines',
    'carts', 'community_event_participations', 'community_event_presence', 'community_room_mutes', 'community_room_reads',
    'community_rooms', 'competition_entry_tickets', 'competition_match_history', 'competition_match_servers',
    'competition_matches', 'competition_score_entries', 'competition_stages', 'competition_standings',
    'competition_team_members', 'coupon_audiences', 'coupon_redemptions', 'coupon_targets', 'crew_team_memberships',
    'entrance_delta_entries', 'entrance_devices', 'entrants', 'event_days', 'event_hub_layouts', 'event_lan_details',
    'event_venues', 'footer_columns', 'footer_links', 'game_ops_deployments', 'game_ops_game_modes',
    'game_ops_minecraft_chat_lines', 'interaction_subject_counters', 'invitation_tokens', 'match_connections',
    'match_result_reports', 'match_slots', 'media_items', 'media_usages', 'messaging_suppressions',
    'order_line_discounts', 'order_lines', 'platform_hub_layouts', 'policy_bindings', 'product_variants', 'quotas',
    'registration_amendments', 'registration_entry_condition_assertions', 'registration_held_tickets',
    'registration_quantity_reductions', 'registration_types', 'resource_claim_reduction_receipts',
    'resource_plan_versions', 'resource_plan_views', 'resource_row_reminders', 'shift_roles', 'themes',
    'waitlist_entries',
];

it('has an index leading with the column of every single-column foreign key, except brand_id of the listed tables', function (): void {
    $rows = DB::select(<<<'SQL'
        select c.conrelid::regclass::text as tbl, a.attname as col
        from pg_constraint c
        join pg_attribute a on a.attrelid = c.conrelid and a.attnum = c.conkey[1]
        where c.contype = 'f'
          and array_length(c.conkey, 1) = 1
          and c.connamespace = current_schema()::regnamespace
          and not exists (
              select 1 from pg_index i
              where i.indrelid = c.conrelid and i.indisvalid and i.indpred is null and i.indkey[0] = c.conkey[1]
          )
        order by 1, 2
        SQL);

    $unindexed = [];

    foreach ($rows as $row) {
        if ($row->col === 'brand_id' && in_array($row->tbl, FOREIGN_KEYS_WITHOUT_INDEX_ALLOWED, true)) {
            continue;
        }

        $unindexed[] = "{$row->tbl}.{$row->col}";
    }

    expect($unindexed)->toBe([], 'Add an index for each of these foreign keys (a migration), or, for a brand_id, name the table in FOREIGN_KEYS_WITHOUT_INDEX_ALLOWED with the reason.');
});

it('keeps the allowlist to tables that still have a brand_id foreign key without a leading index', function (): void {
    $rows = collect(DB::select(<<<'SQL'
        select c.conrelid::regclass::text as tbl
        from pg_constraint c
        join pg_attribute a on a.attrelid = c.conrelid and a.attnum = c.conkey[1]
        where c.contype = 'f' and array_length(c.conkey, 1) = 1 and a.attname = 'brand_id'
          and c.connamespace = current_schema()::regnamespace
          and not exists (
              select 1 from pg_index i
              where i.indrelid = c.conrelid and i.indisvalid and i.indpred is null and i.indkey[0] = c.conkey[1]
          )
        SQL))->pluck('tbl')->all();

    expect(array_values(array_diff(FOREIGN_KEYS_WITHOUT_INDEX_ALLOWED, $rows)))->toBe([]);
});
